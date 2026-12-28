<?php

namespace Touch\Tests\Plugin\Session;

use ArrayObject;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Touch\Application;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Kernel;
use Touch\Plugin\Session\SessionProvider;
use Touch\Plugin\Twig\TwigProvider;
use Twig\Environment;

use function DI\create;
use function DI\factory;

class SessionProviderTest extends TestCase
{
    protected function setUp(): void
    {
        // whatever another test left
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
    }

    private function app(ServiceProvider ...$providers): Application
    {
        return $this->appFrom('production', ...$providers);
    }

    private function appFrom(string $fixture, ServiceProvider ...$providers): Application
    {
        $kernel = new Kernel(__DIR__ . "/../Fixtures/{$fixture}.yml");
        $kernel->addProvider(...$providers);
        return Application::create($kernel);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unknownOptions(): array
    {
        return [
            'option' => [['cookie_same_site' => 'Lax'], 'cookie_same_site'],
            'persistence' => [['persistence' => ['redis' => []]], 'persistence.redis'],
            'ext' => [['persistence' => ['ext' => ['non_lock' => true]]], 'persistence.ext.non_lock'],
            'cache' => [['persistence' => ['cache' => ['pool' => 'x', 'ttl' => 1]]], 'persistence.cache.ttl'],
        ];
    }

    #[Test]
    #[DataProvider('unknownOptions')]
    public function an_unknown_option_is_rejected(array $options, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown SessionProvider option: {$name}");

        $this->app(new SessionProvider($options));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function validOptions(): array
    {
        return [
            'none' => [[]],
            'all' => [[
                'name' => 'app_session-1',
                'cookie_lifetime' => 0,
                'cookie_path' => '/app',
                'cookie_domain' => 'example.com',
                'cookie_secure' => false,
                'cookie_httponly' => false,
                'cookie_samesite' => 'strict',
                'cache_limiter' => '',
                'cache_expire' => 0,
                'persistence' => ['ext' => ['non_locking' => false, 'delete_cookie_on_empty_session' => true]],
            ]],
            'SameSite=None with Secure' => [['cookie_samesite' => 'NONE', 'cookie_secure' => true]],
            'no SameSite' => [['cookie_samesite' => '']],
            'public cache' => [['cache_limiter' => 'public', 'cache_expire' => 5]],
            'empty persistence' => [['persistence' => []]],
        ];
    }

    #[Test]
    #[DataProvider('validOptions')]
    public function valid_options_are_accepted(array $options): void
    {
        $this->expectNotToPerformAssertions();

        $this->app(new SessionProvider($options));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): array
    {
        $cases = [
            'name' => ['', '123', '1e3', 'a b', 'a=b', 'a,b', 'a;b', 'a.b', 'a[0', "a\x01b", 5, null],
            'cookie_secure' => ['yes', 1, null],
            'cookie_httponly' => ['1', null],
            'cookie_samesite' => ['Laxx', true, null],
            'cookie_lifetime' => [-1, '60', null],
            'cache_expire' => [-1, '180'],
            'cookie_path' => [null, "/\r\n", '/; Secure'],
            'cookie_domain' => [false],
            'cache_limiter' => ['no-cache', null],
            'persistence' => ['x', null],
        ];
        $data = [];
        foreach ($cases as $key => $values) {
            foreach ($values as $i => $value) {
                $data["{$key} #{$i}"] = [[$key => $value], $key];
            }
        }
        $data['ext'] = [['persistence' => ['ext' => true]], 'persistence.ext'];
        $data['non_locking'] = [['persistence' => ['ext' => ['non_locking' => 'no']]], 'persistence.ext.non_locking'];
        $data['delete cookie'] = [
            ['persistence' => ['ext' => ['delete_cookie_on_empty_session' => 1]]],
            'persistence.ext.delete_cookie_on_empty_session',
        ];
        $data['None with auto'] = [['cookie_samesite' => 'None'], 'cookie_secure'];
        $data['None without Secure'] = [['cookie_samesite' => 'none', 'cookie_secure' => false], 'cookie_secure'];
        return $data;
    }

    #[Test]
    #[DataProvider('invalidOptions')]
    public function an_invalid_value_is_rejected(array $options, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid SessionProvider option {$key}: it must be ");

        $this->app(new SessionProvider($options));
    }

    #[Test]
    public function a_route_that_does_not_use_the_session_does_not_open_it(): void
    {
        $app = $this->app(new SessionProvider());
        $app->route()->get('/api', fn(ServerRequestInterface $request) => [
            'session' => $request->getAttribute(SessionInterface::class) instanceof SessionInterface,
            'flash' => $request->getAttribute(FlashMessagesInterface::class) instanceof FlashMessagesInterface,
        ]);

        $response = $app->handle(new ServerRequest('GET', '/api'));

        $this->assertSame('{"session":true,"flash":true}', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    /** @return array<string, array{bool}> */
    public static function providerOrders(): array
    {
        return ['Twig first' => [true], 'sessions first' => [false]];
    }

    #[Test]
    #[DataProvider('providerOrders')]
    #[Group('twig')]
    public function the_csrf_functions_of_twig_are_empty_outside_a_request(bool $twigFirst): void
    {
        $providers = [new TwigProvider(), new SessionProvider()];
        $app = $this->app(...($twigFirst ? $providers : array_reverse($providers)));
        $twig = $app->getContainer()->get(Environment::class);

        $page = $twig->createTemplate('[{{ csrf_token() }}][{{ csrf_field() }}]')->render();

        $this->assertSame('[][]', $page);
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    #[Test]
    #[DataProvider('providerOrders')]
    #[Group('twig')]
    public function the_form_functions_of_twig_are_empty_outside_a_request(bool $twigFirst): void
    {
        $providers = [new TwigProvider(), new SessionProvider()];
        $app = $this->app(...($twigFirst ? $providers : array_reverse($providers)));
        $twig = $app->getContainer()->get(Environment::class);

        $page = $twig->createTemplate("{{ old('name', 'd') }}|{{ errors()|length }}|{{ errors('name')|length }}")
            ->render();

        $this->assertSame('d|0|0', $page);
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    /** @return array<string, array{string}> */
    public static function unusableViews(): array
    {
        return ['missing directory' => ['twig-views-missing'], 'not a string' => ['twig-views-not-string']];
    }

    #[Test]
    #[DataProvider('unusableViews')]
    #[Group('twig')]
    public function twig_without_a_views_directory_does_not_stop_the_application(string $fixture): void
    {
        $app = $this->appFrom($fixture, new TwigProvider(), new SessionProvider());
        $app->route()->get('/api', fn() => ['ok' => true]);

        $this->assertSame(200, $app->handle(new ServerRequest('GET', '/api'))->getStatusCode());
    }

    /**
     * An application with sessions in a cache.
     *
     * @param array<string, mixed> $definitions
     * @param array<string, mixed> $cache The `persistence.cache` option.
     */
    private function cached(array $definitions, array $cache = ['pool' => 'sessions']): Application
    {
        $kernel = new Kernel(__DIR__ . '/../Fixtures/production.yml');
        $kernel->getBuilder()->addDefinitions($definitions);
        $kernel->addProvider(new SessionProvider(['persistence' => ['cache' => $cache]]));
        return Application::create($kernel);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidCacheOptions(): array
    {
        return [
            'not an array' => [true, 'persistence.cache'],
            'null' => [null, 'persistence.cache'],
            'no pool' => [[], 'persistence.cache.pool'],
            'empty pool' => [['pool' => ''], 'persistence.cache.pool'],
            'pool object' => [['pool' => new ArrayObject()], 'persistence.cache.pool'],
            'lifetime 0' => [['pool' => 'sessions', 'lifetime' => 0], 'persistence.cache.lifetime'],
            'negative lifetime' => [['pool' => 'sessions', 'lifetime' => -1], 'persistence.cache.lifetime'],
            'lifetime as text' => [['pool' => 'sessions', 'lifetime' => '60'], 'persistence.cache.lifetime'],
            'lifetime null' => [['pool' => 'sessions', 'lifetime' => null], 'persistence.cache.lifetime'],
        ];
    }

    #[Test]
    #[DataProvider('invalidCacheOptions')]
    public function an_invalid_cache_option_is_rejected(mixed $cache, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid SessionProvider option {$key}: it must be ");

        $this->app(new SessionProvider(['persistence' => ['cache' => $cache]]));
    }

    #[Test]
    #[RunInSeparateProcess]
    public function without_lifetime_session_gc_maxlifetime_has_to_be_greater_than_0(): void
    {
        ini_set('session.gc_maxlifetime', '0');
        $pool = ['sessions' => create(ArrayAdapter::class)];
        $this->cached($pool, ['pool' => 'sessions', 'lifetime' => 60]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs the option persistence.cache.lifetime');

        $this->cached($pool);
    }

    #[Test]
    public function the_two_persistences_do_not_go_together(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('persistence.ext and persistence.cache cannot be used together');

        $this->app(new SessionProvider(['persistence' => ['ext' => [], 'cache' => ['pool' => 'sessions']]]));
    }

    #[Test]
    public function the_pool_has_to_be_in_the_container(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("persistence.cache.pool: the container has no service 'sessions'");

        $this->cached([]);
    }

    #[Test]
    public function the_pool_is_only_made_for_a_request_that_needs_it(): void
    {
        $made = new ArrayObject();
        $app = $this->cached(['sessions' => factory(function () use ($made): ArrayAdapter {
            $made[] = true;
            return new ArrayAdapter();
        })], ['pool' => 'sessions', 'lifetime' => 60]);
        $app->route()->get('/api', fn() => ['ok' => true]);
        $app->route()->get('/write', function (ServerRequestInterface $request) {
            $request->getAttribute(SessionInterface::class)->set('user', 'ana');
            return ['ok' => true];
        });

        $app->handle(new ServerRequest('GET', '/api'));
        $this->assertCount(0, $made);

        $response = $app->handle(new ServerRequest('GET', '/write'));
        $this->assertCount(1, $made);
        $this->assertStringStartsWith(ini_get('session.name') . '=', $response->getHeaderLine('Set-Cookie'));
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    #[Test]
    public function a_service_that_is_not_a_pool_is_an_error_at_the_first_use(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) ($context['exception'] ?? $message);
            }
        };
        $app = $this->cached(['sessions' => create(ArrayObject::class), LoggerInterface::class => $logger]);
        $app->route()->get('/write', function (ServerRequestInterface $request) {
            $request->getAttribute(SessionInterface::class)->set('user', 'ana');
            return ['ok' => true];
        });

        $response = $app->handle(new ServerRequest('GET', '/write'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertStringContainsString(
            "persistence.cache.pool: the service 'sessions' must be a Psr\\Cache\\CacheItemPoolInterface, got "
                . 'ArrayObject',
            implode("\n", $logger->messages),
        );
    }
}
