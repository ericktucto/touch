<?php

namespace Touch\Plugin\Session;

use DI\ContainerBuilder;
use InvalidArgumentException;
use LogicException;
use Mezzio\Flash\FlashMessageMiddleware;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Http\Router;
use Touch\Plugin\Twig\TwigProvider;
use Twig\Environment;

use function DI\add;
use function DI\autowire;
use function DI\get;

/**
 * Sessions and flash messages with mezzio-session, on PHP's native session. The routes get them as attributes of the
 * request, `Mezzio\Session\SessionInterface` and `Mezzio\Flash\FlashMessagesInterface`, and the session is only
 * opened when one of them is used. Each request also has its CsrfToken, for CsrfMiddleware, and its PreviousForm, for
 * FormMiddleware, and with TwigProvider the templates have `csrf_token()`, `csrf_field()`, `old()` and `errors()`.
 *
 * It hooks into the router with Router::wrap() and turns `session.use_strict_mode` on.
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

    private const array SAMESITE = ['strict', 'lax', 'none', ''];

    private const array CACHE_LIMITERS = ['nocache', 'private', 'private_no_expire', 'public', ''];

    /**
     * @param array<string, mixed> $options Options of Mezzio\Session\Ext\PhpSessionPersistence: `name`,
     *        `cookie_lifetime`, `cookie_path`, `cookie_domain`, `cookie_secure`, `cookie_httponly`, `cookie_samesite`,
     *        `cache_limiter`, `cache_expire` and `persistence` (`['ext' => ['non_locking' => bool,
     *        'delete_cookie_on_empty_session' => bool]]`). What is not given comes from php.ini, except
     *        `cookie_httponly` (true), `cookie_samesite` ('Lax') and `cookie_secure` ('auto': `Secure` only when the
     *        request is https). `cookie_samesite` can be '' (not sent), and 'None' needs `cookie_secure` true.
     *        An unknown option or an invalid value throws InvalidArgumentException when the application is created.
     */
    public function __construct(private readonly array $options = []) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        $this->assertKnownOptions();
        $this->requirePackage(PhpSessionPersistence::class, 'mezzio/mezzio-session-ext');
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
        if (filter_var(ini_get('session.auto_start'), FILTER_VALIDATE_BOOLEAN)) {
            throw new LogicException(
                'SessionProvider needs session.auto_start turned off: PHP would open the session itself, before Touch',
            );
        }
        // Without it PHP accepts any id the client makes up (session fixation).
        if (ini_get('session.use_strict_mode') !== '1' && ini_set('session.use_strict_mode', '1') === false) {
            throw new LogicException(
                'SessionProvider could not turn session.use_strict_mode on: PHP does not allow it once output has '
                . 'been sent or a session is active. Create the application before that, or set it in php.ini',
            );
        }

        /** @var Router $router */
        $router = $container->get(Router::class);
        /** @var Middleware $middleware */
        $middleware = $container->get(Middleware::class);
        $router->wrap($middleware);
    }

    private function assertKnownOptions(): void
    {
        $unknown = array_keys(array_diff_key($this->options, array_flip(self::OPTIONS)));

        $persistence = $this->options['persistence'] ?? [];
        if (is_array($persistence)) {
            foreach (array_keys(array_diff_key($persistence, ['ext' => true])) as $key) {
                $unknown[] = "persistence.{$key}";
            }
            $ext = $persistence['ext'] ?? [];
            if (is_array($ext)) {
                foreach (array_keys(array_diff_key($ext, array_flip(self::EXT_OPTIONS))) as $key) {
                    $unknown[] = "persistence.ext.{$key}";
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
