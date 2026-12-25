<?php

namespace Touch\Plugin\Session;

use Closure;
use Dflydev\FigCookies\FigRequestCookies;
use Dflydev\FigCookies\FigResponseCookies;
use LogicException;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Mezzio\Session\InitializePersistenceIdInterface;
use Mezzio\Session\Persistence\CacheHeadersGeneratorTrait;
use Mezzio\Session\Session;
use Mezzio\Session\SessionIdentifierAwareInterface;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionPersistenceInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * Mezzio's PhpSessionPersistence with fixes for what mezzio-session-ext 1.22 gets wrong. It serves one request: it
 * remembers whether the session was used and, for SessionReport, what it had at first, whether opening it failed and
 * the id it was saved with.
 *
 * @internal
 */
final class Persistence implements InitializePersistenceIdInterface, SessionPersistenceInterface
{
    use CacheHeadersGeneratorTrait;

    private bool $used = false;

    private bool $openFailed = false;

    /** @var array<string, mixed>|null */
    private ?array $initialData = null;

    private ?string $savedId = null;

    public function __construct(
        private readonly PhpSessionPersistence $persistence,
        private readonly string $cookieName,
        private readonly bool $nonLocking,
        string $cacheLimiter,
        int $cacheExpire,
        private readonly bool $reporting = false,
    ) {
        // the properties of the trait
        $this->cacheLimiter = $cacheLimiter;
        $this->cacheExpire = $cacheExpire;
    }

    /** True once the session of this request has been read, with or without a cookie. */
    public function isUsed(): bool
    {
        return $this->used;
    }

    /**
     * A copy of the data of the session as it was opened, or null if it was not opened or nothing is reported.
     *
     * @return array<string, mixed>|null
     */
    public function initialData(): ?array
    {
        return $this->initialData;
    }

    /**
     * The id the client has after a response whose session was saved without errors, `''` if it has none. Null if the
     * session was not opened or not saved, or nothing is reported.
     */
    public function savedId(): ?string
    {
        return $this->savedId;
    }

    /** True if the last attempt to open the session threw. */
    public function openFailed(): bool
    {
        return $this->openFailed;
    }

    #[\Override]
    public function initializeSessionFromRequest(ServerRequestInterface $request): SessionInterface
    {
        // Until it is open: any of the steps below may throw.
        $this->openFailed = true;
        if ($this->hasSessionCookie($request)) {
            $this->assertNoOutput();
        }
        // Mezzio reads $_SESSION also when it opens no session, and in a process that serves many requests it still
        // has the data of the previous one, maybe of another user.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $_SESSION = [];
        }

        $session = $this->guard('opened', function () use ($request): SessionInterface {
            $session = $this->persistence->initializeSessionFromRequest($request);
            return $this->replaceUnknownId($session);
        });
        $this->used = true;
        $this->openFailed = false;
        if ($this->reporting) {
            $this->initialData = $session->toArray();
        }

        return $session;
    }

    /**
     * In strict mode PHP opens an unknown id (made up, or collected by the GC) as a new one, but Mezzio keeps the one
     * of the cookie, so nothing would ever be saved. Drops the new session: the first write makes another.
     */
    private function replaceUnknownId(SessionInterface $session): SessionInterface
    {
        $id = $this->id($session);
        if ($id === '' || session_id() === $id) {
            return $session;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (!$this->nonLocking) {
                return $session;
            }
            // non_locking has already closed it
            $this->open((string) session_id());
        }
        session_destroy();

        return new Session([], '');
    }

    #[\Override]
    public function persistSession(SessionInterface $session, ResponseInterface $response): ResponseInterface
    {
        // Mezzio asks for the id first, which opens the session of a request that has the cookie but never used it.
        // Without changes there is nothing to save and no cookie to send: just release the lock.
        if (!$session->hasChanged()) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $this->guard('saved', session_write_close(...));
            }
            if ($this->reporting && $this->used) {
                $this->savedId = $this->id($session);
            }
            // Mezzio only sends the cache headers with the cookie, but a page that reads the session depends on who
            // asks for it, so a shared cache must not keep it (PHP's own sessions always send them).
            return $this->used ? $this->addCacheHeadersToResponse($response) : $response;
        }

        $this->assertNoOutput();

        try {
            $saved = $this->guard('saved', function () use ($session, $response): ResponseInterface {
                // With non_locking the session is closed, and Mezzio only destroys an active one: the id from before
                // a login or a logout would keep its data.
                $id = $this->id($session);
                $closed = session_status() !== PHP_SESSION_ACTIVE;
                if ($this->nonLocking && $closed && $id !== '' && $session->isRegenerated()) {
                    $this->open($id);
                }
                return $this->persistence->persistSession($session, $response);
            });
            if ($this->reporting) {
                $this->savedId = $this->cookieId($saved);
            }
            return $saved;
        } finally {
            // Mezzio turns strict mode off to start a regenerated session, and it stays off.
            if (ini_get('session.use_strict_mode') !== '1') {
                ini_set('session.use_strict_mode', '1');
            }
        }
    }

    #[\Override]
    public function initializeId(SessionInterface $session): SessionInterface
    {
        return $this->persistence->initializeId($session);
    }

    /**
     * PHP only warns when it cannot open or write a session (save_path, Redis down...), and the data would be lost in
     * silence. Throws after the call, not from the error handler, so that Mezzio finishes what it was doing.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     * @throws RuntimeException
     */
    private function guard(string $action, Closure $call): mixed
    {
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING);
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }
        if ($warnings !== []) {
            throw new RuntimeException("The session could not be {$action}: " . implode('; ', $warnings));
        }
        return $result;
    }

    private function id(SessionInterface $session): string
    {
        return $session instanceof SessionIdentifierAwareInterface ? $session->getId() : '';
    }

    /**
     * The id of the session cookie of the response: Mezzio makes the new one while it saves, and the session keeps the
     * old one. session_id() would not do: in a process that serves many requests it may be the one of another.
     */
    private function cookieId(ResponseInterface $response): string
    {
        $cookie = FigResponseCookies::get($response, $this->cookieName);

        // delete_cookie_on_empty_session sends it expired: the client is left with none.
        return $cookie->getMaxAge() < 0 ? '' : (string) $cookie->getValue();
    }

    private function open(string $id): void
    {
        session_id($id);
        session_start(['use_cookies' => false, 'use_only_cookies' => true, 'cache_limiter' => '']);
    }

    /** Where Mezzio looks for the cookie: the header and, without it, the cookie params. */
    private function hasSessionCookie(ServerRequestInterface $request): bool
    {
        if ($request->getHeaderLine('Cookie') === '') {
            return (string) ($request->getCookieParams()[$this->cookieName] ?? '') !== '';
        }
        return (string) FigRequestCookies::get($request, $this->cookieName)->getValue() !== '';
    }

    /**
     * PHP cannot open a session once output has been sent: it only warns, and the data would be lost in silence.
     *
     * @throws LogicException
     */
    private function assertNoOutput(): void
    {
        if (headers_sent($file, $line)) {
            throw new LogicException(
                "The session cannot be used: output already started in {$file}:{$line}. Do not print anything (echo, "
                . 'dump()...) before the response, or turn output_buffering on',
            );
        }
    }
}
