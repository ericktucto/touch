<?php

namespace Touch\Plugin\Session;

use Closure;
use Dflydev\FigCookies\FigRequestCookies;
use Mezzio\Session\Persistence\CacheHeadersGeneratorTrait;
use Mezzio\Session\Persistence\SessionCookieAwareTrait;
use Mezzio\Session\Session;
use Mezzio\Session\SessionIdentifierAwareInterface;
use Mezzio\Session\SessionInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

/**
 * Sessions in a PSR-6 cache pool, without PHP's sessions: it calls no session_*() function and does not touch
 * $_SESSION. It serves one request.
 *
 * The id of a session that is in the pool only changes with regenerate(). The first write of a new session, also when
 * the cookie is not of one in the pool, makes its id. The id is not in the key of the entry, which pools log.
 *
 * There is no locking. An entry is only written under an existing id while it is still in the pool, which makes it less
 * likely that a request that started before a logout brings the old session back, but not impossible: PSR-6 cannot
 * close the gap between getItem() and save().
 *
 * @internal
 */
final class CachePersistence implements TrackedPersistence
{
    use CacheHeadersGeneratorTrait;
    use SessionCookieAwareTrait;

    private const string KEY_PREFIX = 'touch.session.';

    /** A key that is never the one of a session, to ask a pool whether it answers. */
    private const string PROBE_KEY = self::KEY_PREFIX . 'probe';

    /** 16 random bytes in hexadecimal. PSR-6 forbids some characters in a key, and a client can send any cookie. */
    private const string ID_PATTERN = '/^[0-9a-f]{32}\z/';

    private ?CacheItemPoolInterface $pool = null;

    private readonly int $lifetime;

    private bool $used = false;

    private bool $openFailed = false;

    /** @var array<string, mixed>|null */
    private ?array $initialData = null;

    private ?string $savedId = null;

    /** True if the request brought a session cookie, valid or not. */
    private bool $hadCookie = false;

    /** The id of the entry the session was read from, `''` if there was none. */
    private string $openedId = '';

    /** The id that initializeId() made, which is not in the pool yet. */
    private string $newId = '';

    /**
     * @param Closure(): CacheItemPoolInterface $createPool Called the first time the session needs the pool.
     * @param array<string, mixed> $options The options of SessionProvider, with its defaults and `cookie_secure`
     *        already a boolean. What is not given comes from php.ini, as with PHP's sessions.
     */
    public function __construct(
        private readonly Closure $createPool,
        array $options,
        private readonly bool $reporting = false,
    ) {
        /** @var array{cache?: array{lifetime?: int}} $persistence */
        $persistence = $options['persistence'] ?? [];
        $this->lifetime = $persistence['cache']['lifetime'] ?? (int) ini_get('session.gc_maxlifetime');

        // the properties of the traits
        $this->cacheLimiter = (string) ($options['cache_limiter'] ?? ini_get('session.cache_limiter'));
        $this->cacheExpire = (int) ($options['cache_expire'] ?? ini_get('session.cache_expire'));
        $this->cookieName = (string) ($options['name'] ?? ini_get('session.name'));
        $this->cookieLifetime = (int) ($options['cookie_lifetime'] ?? ini_get('session.cookie_lifetime'));
        $this->cookiePath = (string) ($options['cookie_path'] ?? ini_get('session.cookie_path'));
        $this->cookieDomain = (string) ($options['cookie_domain'] ?? ini_get('session.cookie_domain'));
        $this->cookieSecure = filter_var(
            $options['cookie_secure'] ?? ini_get('session.cookie_secure'),
            FILTER_VALIDATE_BOOLEAN,
        );
        $this->cookieHttpOnly = filter_var(
            $options['cookie_httponly'] ?? ini_get('session.cookie_httponly'),
            FILTER_VALIDATE_BOOLEAN,
        );
        $this->cookieSameSite = (string) ($options['cookie_samesite'] ?? ini_get('session.cookie_samesite'));
        // An emptied session sends its cookie expired.
        $this->deleteCookieOnEmptySession = true;
    }

    #[\Override]
    public function isUsed(): bool
    {
        return $this->used;
    }

    #[\Override]
    public function initialData(): ?array
    {
        return $this->initialData;
    }

    #[\Override]
    public function savedId(): ?string
    {
        return $this->savedId;
    }

    #[\Override]
    public function openFailed(): bool
    {
        return $this->openFailed;
    }

    #[\Override]
    public function initializeSessionFromRequest(ServerRequestInterface $request): SessionInterface
    {
        // Until it is open: the steps below may throw.
        $this->openFailed = true;
        $cookie = $this->cookieValue($request);
        $this->hadCookie = $cookie !== '';

        $session = new Session([], '');
        // Any other value is as no cookie: a made up id would be saved as it is (session fixation).
        if (preg_match(self::ID_PATTERN, $cookie) === 1) {
            $data = $this->guard('opened', function () use ($cookie): ?array {
                $item = $this->pool()->getItem($this->key($cookie));
                /** @var mixed $value */
                $value = $item->isHit() ? $item->get() : null;

                return is_array($value) ? $value : null;
            });
            if ($data !== null) {
                /** @var array<string, mixed> $data */
                $session = new Session($data, $cookie);
                $this->openedId = $cookie;
            }
        }

        $this->used = true;
        $this->openFailed = false;
        if ($this->reporting) {
            $this->initialData = $session->toArray();
        }

        return $session;
    }

    #[\Override]
    public function persistSession(SessionInterface $session, ResponseInterface $response): ResponseInterface
    {
        // Asking a LazySession for its id would open it.
        if (!$this->used) {
            return $response;
        }

        $id = $this->id($session);
        if (!$session->hasChanged()) {
            // The life of a session counts from its last use, and PSR-6 cannot extend it without writing.
            $kept = $id !== '' && $this->write($id, null);
            $this->report($kept ? $id : '');

            return $this->addCacheHeadersToResponse($response);
        }

        $data = $session->toArray();
        if ($data === []) {
            $this->delete($this->openedId);
            $this->report('');
            if ($this->hadCookie) {
                $response = $this->addSessionCookieHeaderToResponse($response, '', $session);
            }

            return $this->addCacheHeadersToResponse($response);
        }

        /** @var array<string, mixed> $data */
        if ($id === '' || $session->isRegenerated()) {
            // Before saving the new one: the session of before a login or a logout must not stay alive.
            $this->delete($this->openedId);
            $id = $id !== '' && $id === $this->newId ? $id : $this->generateId();
            $this->write($id, $data, isNew: true);
        } elseif (!$this->write($id, $data)) {
            // Deleted by another request, such as a logout: saving it, or sending its cookie, would bring it back.
            $this->report('');

            return $this->addCacheHeadersToResponse($response);
        }

        $this->report($id);
        $response = $this->addSessionCookieHeaderToResponse($response, $id, $session);

        return $this->addCacheHeadersToResponse($response);
    }

    #[\Override]
    public function initializeId(SessionInterface $session): SessionInterface
    {
        $id = $this->id($session);
        if ($id !== '' && (!$session->isRegenerated() || $id === $this->newId)) {
            return $session;
        }
        $this->newId = $this->generateId();

        // Marked as regenerated so that it is saved, and so that CsrfToken still drops the token of before.
        return (new Session($session->toArray(), $this->newId))->regenerate();
    }

    /**
     * Writes the entry of a session and renews its life. Null data keeps what the pool has now, which may be newer than
     * what this request read.
     *
     * @param array<string, mixed>|null $data
     * @return bool False, and nothing written, if the entry of an id that is not new is no longer in the pool.
     */
    private function write(string $id, ?array $data, bool $isNew = false): bool
    {
        return $this->guard('saved', function () use ($id, $data, $isNew): bool {
            $pool = $this->pool();
            $item = $pool->getItem($this->key($id));
            if (!$isNew && !$item->isHit()) {
                // Some pools answer a miss when they fail. Deleting what is never there tells apart a pool that is
                // down, whose changes must not be lost in silence. Not the entry itself: after a read that failed only
                // once, that would delete a live session.
                if (!$pool->deleteItem(self::PROBE_KEY)) {
                    throw new RuntimeException('the cache pool does not answer');
                }

                return false;
            }
            if ($data !== null) {
                $item->set($data);
            }
            $item->expiresAfter($this->lifetime);
            if (!$pool->save($item)) {
                throw new RuntimeException('the cache pool did not save it');
            }

            return true;
        });
    }

    private function delete(string $id): void
    {
        if ($id === '') {
            return;
        }
        $this->guard('saved', function () use ($id): void {
            if (!$this->pool()->deleteItem($this->key($id))) {
                throw new RuntimeException('the cache pool did not delete the previous one');
            }
        });
    }

    private function pool(): CacheItemPoolInterface
    {
        return $this->pool ??= ($this->createPool)();
    }

    /** Without the id, which is all it takes to use the session. PSR-6 only guarantees keys of up to 64 characters. */
    private function key(string $id): string
    {
        return self::KEY_PREFIX . substr(hash('sha256', $id), 0, 32);
    }

    /**
     * A pool may throw anything, and its message alone would not say that it is the session.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     * @throws RuntimeException
     */
    private function guard(string $action, Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "The session could not be {$action}: {$exception->getMessage()}",
                previous: $exception,
            );
        }
    }

    private function report(string $id): void
    {
        if ($this->reporting) {
            $this->savedId = $id;
        }
    }

    private function id(SessionInterface $session): string
    {
        return $session instanceof SessionIdentifierAwareInterface ? $session->getId() : '';
    }

    private function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** The header and, without it, the cookie params, as Persistence::hasSessionCookie(). */
    private function cookieValue(ServerRequestInterface $request): string
    {
        $name = (string) $this->cookieName;
        /** @var mixed $value */
        $value = $request->getHeaderLine('Cookie') === ''
            ? ($request->getCookieParams()[$name] ?? '')
            : FigRequestCookies::get($request, $name)->getValue();

        // `name[]=x` in the cookie params is an array.
        return is_string($value) ? $value : '';
    }
}
