<?php

namespace Touch\Plugin\Session;

use DI\ContainerBuilder;
use InvalidArgumentException;
use LogicException;
use Mezzio\Flash\FlashMessageMiddleware;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Mezzio\Session\Session;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Http\Router;
use Touch\Plugin\Twig\TwigProvider;
use Twig\Environment;

use function DI\add;
use function DI\autowire;
use function DI\get;

/**
 * Sessions and flash messages with mezzio-session, on PHP's native session or, with `persistence.cache`, in a PSR-6
 * cache pool of the container. The routes get them as attributes of the request, `Mezzio\Session\SessionInterface` and
 * `Mezzio\Flash\FlashMessagesInterface`, and the session is only opened when one of them is used. Each request also has
 * its CsrfToken, for CsrfMiddleware, and its PreviousForm, for FormMiddleware, and with TwigProvider the templates
 * have `csrf_token()`, `csrf_field()`, `old()` and `errors()`.
 *
 * It hooks into the router with Router::wrap(). It needs `session.auto_start` off and, with PHP's sessions, turns
 * `session.use_strict_mode` on.
 *
 * @api
 */
final class SessionProvider extends AbstractServiceProvider
{
    private const array OPTIONS = [
        'name',
        'cookie_lifetime',
        'cookie_path',
        'cookie_domain',
        'cookie_secure',
        'cookie_httponly',
        'cookie_samesite',
        'cache_limiter',
        'cache_expire',
        'persistence',
    ];

    private const array EXT_OPTIONS = ['non_locking', 'delete_cookie_on_empty_session'];

    private const array CACHE_OPTIONS = ['pool', 'lifetime'];

    private const array SAMESITE = ['strict', 'lax', 'none', ''];

    private const array CACHE_LIMITERS = ['nocache', 'private', 'private_no_expire', 'public', ''];

    /**
     * @param array<string, mixed> $options Options of Mezzio\Session\Ext\PhpSessionPersistence: `name`,
     *        `cookie_lifetime`, `cookie_path`, `cookie_domain`, `cookie_secure`, `cookie_httponly`, `cookie_samesite`,
     *        `cache_limiter`, `cache_expire` and `persistence`, which is `['ext' => ['non_locking' => bool,
     *        'delete_cookie_on_empty_session' => bool]]` for PHP's sessions or `['cache' => ['pool' => string,
     *        'lifetime' => int]]` for a cache: `pool` is the id of a PSR-6 pool in the container, and `lifetime` the
     *        seconds a session lasts without being used (by default, `session.gc_maxlifetime`). What is not given
     *        comes from php.ini, except `cookie_httponly` (true), `cookie_samesite` ('Lax') and `cookie_secure`
     *        ('auto': `Secure` only when the request is https). `cookie_samesite` can be '' (not sent), and 'None'
     *        needs `cookie_secure` true. An unknown option or an invalid value throws InvalidArgumentException when
     *        the application is created.
     */
    public function __construct(private readonly array $options = []) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        $this->assertKnownOptions();
        if ($this->usesCache()) {
            $this->requirePackage(Session::class, 'mezzio/mezzio-session');
            $this->requirePackage(CacheItemPoolInterface::class, 'psr/cache');
        } else {
            $this->requirePackage(PhpSessionPersistence::class, 'mezzio/mezzio-session-ext');
        }
        $this->requirePackage(FlashMessageMiddleware::class, 'mezzio/mezzio-flash');
        $options = [
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => 'auto',
            ...$this->options,
        ];
        $this->assertValidValues($options);
        $builder->addDefinitions([
            Middleware::class => autowire()->constructorParameter('options', $options),
            RequestHolder::class => autowire(),
            SessionReporter::class => autowire(),
        ]);
        // Twig is optional, and FormExtension extends one of its classes. TwigProvider adds these extensions to the
        // environment when it builds it, whatever the order of the providers.
        if (class_exists(Environment::class)) {
            $builder->addDefinitions([TwigProvider::EXTENSIONS => add([get(FormExtension::class)])]);
        }
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        // Also with a cache: PHP would open a session of its own on every request, with its cookie, its cache headers
        // and its lock.
        if (filter_var(ini_get('session.auto_start'), FILTER_VALIDATE_BOOLEAN)) {
            throw new LogicException(
                'SessionProvider needs session.auto_start turned off: PHP would open the session itself, before Touch',
            );
        }
        if ($this->usesCache()) {
            $this->assertPoolExists($container);
        } else {
            $this->turnStrictModeOn();
        }

        /** @var Router $router */
        $router = $container->get(Router::class);
        /** @var Middleware $middleware */
        $middleware = $container->get(Middleware::class);
        $router->wrap($middleware);
    }

    private function usesCache(): bool
    {
        $persistence = $this->options['persistence'] ?? [];

        return is_array($persistence) && array_key_exists('cache', $persistence);
    }

    /** Only that it exists: making it here would do so also in the requests that do not use the session. */
    private function assertPoolExists(ContainerInterface $container): void
    {
        /** @var array{cache: array{pool: string}} $persistence */
        $persistence = $this->options['persistence'];
        $pool = $persistence['cache']['pool'];
        if (!$container->has($pool)) {
            throw new InvalidArgumentException(
                "SessionProvider option persistence.cache.pool: the container has no service '{$pool}'",
            );
        }
    }

    private function turnStrictModeOn(): void
    {
        // Without it PHP accepts any id the client makes up (session fixation).
        if (ini_get('session.use_strict_mode') !== '1' && ini_set('session.use_strict_mode', '1') === false) {
            throw new LogicException(
                'SessionProvider could not turn session.use_strict_mode on: PHP does not allow it once output has '
                . 'been sent or a session is active. Create the application before that, or set it in php.ini',
            );
        }
    }

    private function assertKnownOptions(): void
    {
        $unknown = array_keys(array_diff_key($this->options, array_flip(self::OPTIONS)));

        $persistence = $this->options['persistence'] ?? [];
        if (is_array($persistence)) {
            foreach (array_keys(array_diff_key($persistence, ['ext' => true, 'cache' => true])) as $key) {
                $unknown[] = "persistence.{$key}";
            }
            foreach (['ext' => self::EXT_OPTIONS, 'cache' => self::CACHE_OPTIONS] as $store => $known) {
                $options = $persistence[$store] ?? [];
                if (is_array($options)) {
                    foreach (array_keys(array_diff_key($options, array_flip($known))) as $key) {
                        $unknown[] = "persistence.{$store}.{$key}";
                    }
                }
            }
        }

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown SessionProvider option: ' . implode(', ', $unknown));
        }
    }

    /**
     * Fails when the application is created: at the first login Mezzio would answer 500 after saving the session.
     *
     * @param array<string, mixed> $options The options over the defaults of Touch.
     */
    private function assertValidValues(array $options): void
    {
        foreach ($options as $key => $value) {
            $expected = match ($key) {
                'name' => $this->isCookieName($value) ? null : 'a cookie name that PHP accepts as session.name',
                'cookie_secure' => in_array($value, [true, false, 'auto'], true) ? null : "true, false or 'auto'",
                'cookie_httponly' => is_bool($value) ? null : 'a boolean',
                'cookie_samesite' => is_string($value) && in_array(strtolower($value), self::SAMESITE, true)
                    ? null
                    : "'Strict', 'Lax', 'None' or ''",
                'cookie_lifetime', 'cache_expire' => is_int($value) && $value >= 0 ? null : 'an integer, 0 or more',
                'cookie_path', 'cookie_domain' => is_string($value) && preg_match('/[\x00-\x1F\x7F;]/', $value) === 0
                    ? null
                    : "a string without ';' or control characters",
                'cache_limiter' => in_array($value, self::CACHE_LIMITERS, true)
                    ? null
                    : "'nocache', 'private', 'private_no_expire', 'public' or ''",
                default => null,
            };
            if ($expected !== null) {
                throw $this->invalid($key, $expected, $value);
            }
        }

        // Browsers drop a SameSite=None cookie without Secure, so the session would not last.
        $sameSite = $options['cookie_samesite'] ?? '';
        if (is_string($sameSite) && strtolower($sameSite) === 'none' && $options['cookie_secure'] !== true) {
            throw $this->invalid('cookie_secure', "true with cookie_samesite 'None'", $options['cookie_secure']);
        }

        $this->assertValidPersistence(array_key_exists('persistence', $options) ? $options['persistence'] : []);
    }

    private function assertValidPersistence(mixed $persistence): void
    {
        if (!is_array($persistence)) {
            throw $this->invalid('persistence', 'an array', $persistence);
        }
        $ext = array_key_exists('ext', $persistence) ? $persistence['ext'] : [];
        if (!is_array($ext)) {
            throw $this->invalid('persistence.ext', 'an array', $ext);
        }
        foreach ($ext as $key => $value) {
            if (!is_bool($value)) {
                throw $this->invalid("persistence.ext.{$key}", 'a boolean', $value);
            }
        }
        if (array_key_exists('cache', $persistence)) {
            if (array_key_exists('ext', $persistence)) {
                throw new InvalidArgumentException(
                    'SessionProvider options persistence.ext and persistence.cache cannot be used together',
                );
            }
            $this->assertValidCache($persistence['cache']);
        }
    }

    private function assertValidCache(mixed $cache): void
    {
        if (!is_array($cache)) {
            throw $this->invalid('persistence.cache', 'an array', $cache);
        }
        $pool = $cache['pool'] ?? null;
        if (!is_string($pool) || $pool === '') {
            throw $this->invalid('persistence.cache.pool', 'the id of a service of the container', $pool);
        }
        if (array_key_exists('lifetime', $cache) && (!is_int($cache['lifetime']) || $cache['lifetime'] <= 0)) {
            throw $this->invalid('persistence.cache.lifetime', 'an integer greater than 0', $cache['lifetime']);
        }
        // The default: with it, no session would last.
        if (!array_key_exists('lifetime', $cache) && (int) ini_get('session.gc_maxlifetime') <= 0) {
            throw new InvalidArgumentException(
                'SessionProvider needs the option persistence.cache.lifetime: session.gc_maxlifetime, its default, '
                . 'is not greater than 0',
            );
        }
    }

    /** PHP's own rule for session.name, and no control characters. */
    private function isCookieName(mixed $name): bool
    {
        return is_string($name)
            && $name !== ''
            && !is_numeric($name)
            && preg_match('/[=,;.\[ \x00-\x1F\x7F]/', $name) === 0;
    }

    private function invalid(string $key, string $expected, mixed $value): InvalidArgumentException
    {
        $received = is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value);

        return new InvalidArgumentException(
            "Invalid SessionProvider option {$key}: it must be {$expected}, got {$received}",
        );
    }
}
