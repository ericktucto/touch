<?php

namespace Touch\Plugin\Session;

use DI\Container;
use LogicException;
use Mezzio\Flash\FlashMessageMiddleware;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Mezzio\Session\Ext\PhpSessionPersistenceFactory;
use Mezzio\Session\SessionIdentifierAwareInterface;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionMiddleware;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds the session and the flash messages to each request, with Mezzio's two middleware. A request that uses the
 * session also ages the flash messages, whether it reads them or not. It also gives each request its CsrfToken and its
 * PreviousForm, which has flash messages of its own, so that the form is not among the ones of the application. When
 * something listens to SessionReporter, it reports each request once its session is saved, or has failed.
 *
 * @internal
 *
 * @psalm-type StoredForm = array{errors: array<string, list<string>>, input: array<array-key, mixed>}
 */
final class Middleware implements MiddlewareInterface
{
    private const string FORM_SESSION_KEY = SessionKeys::FORM_FLASH;

    /** @var array<int, PhpSessionPersistence> by the value of `cookie_secure`: Mezzio's keeps nothing of a request */
    private array $mezzio = [];

    /**
     * @param array<string, mixed> $options The options of SessionProvider, with its defaults.
     */
    public function __construct(
        private readonly array $options,
        private readonly RequestHolder $holder,
        private readonly SessionReporter $reporter,
        private readonly ContainerInterface $container,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $options = $this->options;
        if (($options['cookie_secure'] ?? null) === 'auto') {
            $options['cookie_secure'] = $request->getUri()->getScheme() === 'https';
        }

        $reporting = $this->reporter->isListening();
        $persistence = $this->persistence($options, $reporting);
        $flash = new FlashMessageMiddleware(LazyFlashMessages::class, attributeKey: FlashMessagesInterface::class);

        // Runs inside FlashMessageMiddleware and SessionMiddleware: around the route, before the session is saved.
        $route = new class (
            $persistence,
            $this->holder,
            $handler,
            self::FORM_SESSION_KEY,
        ) implements RequestHandlerInterface {
            // For the report, which also needs them when an exception gets this far.
            public ?SessionInterface $session = null;
            public ?LazyFlashMessages $messages = null;
            public ?LazyFlashMessages $flashOfForm = null;

            public function __construct(
                private readonly TrackedPersistence $persistence,
                private readonly RequestHolder $holder,
                private readonly RequestHandlerInterface $handler,
                private readonly string $formSessionKey,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $messages = $request->getAttribute(FlashMessagesInterface::class);
                /** @var SessionInterface $session */
                $session = $request->getAttribute(SessionInterface::class);
                $token = new CsrfToken($session);
                $flashOfForm = LazyFlashMessages::createFromSession($session, $this->formSessionKey);
                $form = new PreviousForm($flashOfForm);
                $this->session = $session;
                $this->messages = $messages instanceof LazyFlashMessages ? $messages : null;
                $this->flashOfForm = $flashOfForm instanceof LazyFlashMessages ? $flashOfForm : null;
                $previous = $this->holder->swap($token, $form);
                try {
                    $response = $this->handler->handle(
                        $request
                            ->withAttribute(CsrfToken::class, $token)
                            ->withAttribute(PreviousForm::class, $form),
                    );
                } finally {
                    $this->holder->swap(...$previous);
                }
                $token->forgetIfRegenerated();
                if ($this->persistence->isUsed()) {
                    foreach ([$messages, $flashOfForm] as $flash) {
                        if ($flash instanceof LazyFlashMessages) {
                            $flash->load();
                        }
                    }
                }
                return $response;
            }
        };

        $withFlash = new class ($flash, $route) implements RequestHandlerInterface {
            public function __construct(
                private readonly MiddlewareInterface $flash,
                private readonly RequestHandlerInterface $handler,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->flash->process($request, $this->handler);
            }
        };

        $threw = true;
        try {
            $response = (new SessionMiddleware($persistence))->process($request, $withFlash);
            $threw = false;

            return $response;
        } finally {
            // Only an exception leaves it open. Do not save half made changes, nor leave them to the next request of
            // a process that serves many. With a cache, PHP's sessions are not Touch's to close.
            if ($persistence instanceof Persistence && session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
                $_SESSION = [];
            }
            if ($reporting) {
                $this->reporter->report($this->summary(
                    $persistence,
                    $route->session,
                    $route->messages,
                    $route->flashOfForm,
                    // The router answers 500 to a session that could not be opened, inside this middleware.
                    $threw || $persistence->openFailed(),
                ));
            }
        }
    }

    /** Only reads what the request opened and loaded: it never opens the session. */
    private function summary(
        TrackedPersistence $persistence,
        ?SessionInterface $session,
        ?LazyFlashMessages $messages,
        ?LazyFlashMessages $flashOfForm,
        bool $failed,
    ): SessionReport {
        // A cache has no locks.
        $nonLocking = isset($this->options['persistence']['cache'])
            || !empty($this->options['persistence']['ext']['non_locking']);
        if ($session === null || !$persistence->isUsed()) {
            return new SessionReport(failed: $failed, nonLocking: $nonLocking);
        }

        $data = $session->toArray();
        $internal = [
            FlashMessagesInterface::FLASH_NEXT => true,
            SessionKeys::CSRF_TOKEN => true,
            self::FORM_SESSION_KEY => true,
        ];
        /** @var array<array-key, array{value: mixed, hops: int}> $flashNext */
        $flashNext = $data[FlashMessagesInterface::FLASH_NEXT] ?? [];
        /** @var StoredForm|null $formNow */
        $formNow = $flashOfForm?->loadedFlashes()[SessionKeys::PREVIOUS_FORM] ?? null;
        /** @var array<string, array{value: StoredForm}> $forms */
        $forms = $data[self::FORM_SESSION_KEY] ?? [];

        // Without a save the client keeps the cookie it had.
        $openedId = $session instanceof SessionIdentifierAwareInterface ? $session->getId() : '';

        return new SessionReport(
            opened: true,
            changed: $session->hasChanged(),
            failed: $failed,
            regenerated: $session->isRegenerated(),
            id: $persistence->savedId() ?? $openedId,
            nonLocking: $nonLocking,
            before: array_diff_key($persistence->initialData() ?? [], $internal),
            after: array_diff_key($data, $internal),
            flashNow: $messages?->loadedFlashes() ?? [],
            flashNext: array_map(fn(array $message): mixed => $message['value'], $flashNext),
            formNow: $formNow,
            formNext: $forms[SessionKeys::PREVIOUS_FORM]['value'] ?? null,
        );
    }

    /** @param array<string, mixed> $options The options of this request. */
    private function persistence(array $options, bool $reporting): TrackedPersistence
    {
        if (isset($options['persistence']['cache'])) {
            /** @var string $id */
            $id = $options['persistence']['cache']['pool'];

            // The pool is only asked for when a session needs it.
            return new CachePersistence(fn(): CacheItemPoolInterface => $this->pool($id), $options, $reporting);
        }

        return new Persistence(
            $this->mezzio[(int) !empty($options['cookie_secure'])] ??= self::mezzio($options),
            (string) ($options['name'] ?? ini_get('session.name')),
            !empty($options['persistence']['ext']['non_locking']),
            (string) ($options['cache_limiter'] ?? ini_get('session.cache_limiter')),
            (int) ($options['cache_expire'] ?? ini_get('session.cache_expire')),
            $reporting,
        );
    }

    /** @throws LogicException if the service is not a PSR-6 pool */
    private function pool(string $id): CacheItemPoolInterface
    {
        /** @var mixed $pool */
        $pool = $this->container->get($id);
        if (!$pool instanceof CacheItemPoolInterface) {
            throw new LogicException(
                "SessionProvider option persistence.cache.pool: the service '{$id}' must be a "
                . CacheItemPoolInterface::class . ', got ' . get_debug_type($pool),
            );
        }

        return $pool;
    }

    /** @param array<string, mixed> $options */
    private static function mezzio(array $options): PhpSessionPersistence
    {
        // Through Mezzio's factory: PhpSessionPersistence::fromConfigArray() is marked as internal to Mezzio.
        return (new PhpSessionPersistenceFactory())(new Container(['config' => ['session' => $options]]));
    }
}
