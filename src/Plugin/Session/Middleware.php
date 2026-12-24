<?php

namespace Touch\Plugin\Session;

use DI\Container;
use Mezzio\Flash\FlashMessageMiddleware;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Mezzio\Session\Ext\PhpSessionPersistenceFactory;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds the session and the flash messages to each request, with Mezzio's two middleware. A request that uses the
 * session also ages the flash messages, whether it reads them or not. It also gives each request its CsrfToken and its
 * PreviousForm, which has flash messages of its own, so that the form is not among the ones of the application.
 *
 * @internal
 */
final class Middleware implements MiddlewareInterface
{
    private const string FORM_SESSION_KEY = '_touch_form';

    /** @var array<int, PhpSessionPersistence> by the value of `cookie_secure`: Mezzio's keeps nothing of a request */
    private array $mezzio = [];

    /**
     * @param array<string, mixed> $options The options of SessionProvider, with its defaults.
     */
    public function __construct(private readonly array $options, private readonly RequestHolder $holder) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $options = $this->options;
        if (($options['cookie_secure'] ?? null) === 'auto') {
            $options['cookie_secure'] = $request->getUri()->getScheme() === 'https';
        }

        $persistence = new Persistence(
            $this->mezzio[(int) !empty($options['cookie_secure'])] ??= self::mezzio($options),
            (string) ($options['name'] ?? ini_get('session.name')),
            !empty($options['persistence']['ext']['non_locking']),
            (string) ($options['cache_limiter'] ?? ini_get('session.cache_limiter')),
            (int) ($options['cache_expire'] ?? ini_get('session.cache_expire')),
        );
        $flash = new FlashMessageMiddleware(LazyFlashMessages::class, attributeKey: FlashMessagesInterface::class);

        // Runs inside FlashMessageMiddleware and SessionMiddleware: around the route, before the session is saved.
        $route = new class (
            $persistence,
            $this->holder,
            $handler,
            self::FORM_SESSION_KEY,
        ) implements RequestHandlerInterface {
            public function __construct(
                private readonly Persistence $persistence,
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

        try {
            return (new SessionMiddleware($persistence))->process($request, $withFlash);
        } finally {
            // Only an exception leaves it open. Do not save half made changes, nor leave them to the next request of
            // a process that serves many.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
                $_SESSION = [];
            }
        }
    }

    /** @param array<string, mixed> $options */
    private static function mezzio(array $options): PhpSessionPersistence
    {
        // Through Mezzio's factory: PhpSessionPersistence::fromConfigArray() is marked as internal to Mezzio.
        return (new PhpSessionPersistenceFactory())(new Container(['config' => ['session' => $options]]));
    }
}
