<?php

namespace Touch\Plugin\Session;

use Closure;
use Dflydev\FigCookies\FigRequestCookies;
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
 * remembers whether the session was used.
 *
 * @internal
 */
final class Persistence implements InitializePersistenceIdInterface, SessionPersistenceInterface
{
    use CacheHeadersGeneratorTrait;

    private bool $used = false;

    public function __construct(
        private readonly PhpSessionPersistence $persistence,
        private readonly string $cookieName,
        private readonly bool $nonLocking,
        string $cacheLimiter,
        int $cacheExpire,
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

    #[\Override]
    public function initializeSessionFromRequest(ServerRequestInterface $request): SessionInterface
    {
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
            // Mezzio only sends the cache headers with the cookie, but a page that reads the session depends on who
            // asks for it, so a shared cache must not keep it (PHP's own sessions always send them).
            return $this->used ? $this->addCacheHeadersToResponse($response) : $response;
        }

        $this->assertNoOutput();

        try {
            return $this->guard('saved', function () use ($session, $response): ResponseInterface {
                // With non_locking the session is closed, and Mezzio only destroys an active one: the id from before
                // a login or a logout would keep its data.
                $id = $this->id($session);
                $closed = session_status() !== PHP_SESSION_ACTIVE;
                if ($this->nonLocking && $closed && $id !== '' && $session->isRegenerated()) {
                    $this->open($id);
                }
                return $this->persistence->persistSession($session, $response);
            });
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
