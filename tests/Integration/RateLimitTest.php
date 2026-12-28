<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\CacheRateLimitStorage;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\RateLimit;
use Touch\Http\RateLimitResult;
use Touch\Http\TrustedProxies;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Touch\Tests\Integration\Fixtures\ErrorPages;
use Touch\Tests\Integration\Fixtures\RateLimit\FakeClock;
use Touch\Tests\Integration\Fixtures\RateLimit\MemoryPool;

class RateLimitTest extends TestCase
{
    private const string ANA = '203.0.113.7';
    private const string OTHER = '198.51.100.9';

    private FakeClock $clock;
    private MemoryPool $pool;
    private CacheRateLimitStorage $storage;
    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->pool = new MemoryPool($this->clock);
        $this->storage = new CacheRateLimitStorage($this->pool, $this->clock);
        $this->logger = new ArrayLogger();
    }

    /** @param array<string, mixed> $definitions */
    private function app(array $definitions = []): Application
    {
        $kernel = new Kernel(__DIR__ . '/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger, ...$definitions]);
        return Application::create($kernel);
    }

    private function limit(string $name = 'api', int $max = 2, int $perSeconds = 60): RateLimit
    {
        return new RateLimit($this->storage, $name, $max, $perSeconds);
    }

    private function appWithLimit(RateLimit $limit): Application
    {
        $app = $this->app();
        $app->route()->get('/limited', fn() => ['ok' => true])->middleware($limit);
        return $app;
    }

    /** @param array<string, string> $headers */
    private function get(
        Application $app,
        string $path = '/limited',
        string $ip = self::ANA,
        array $headers = [],
    ): ResponseInterface {
        return $app->handle(new ServerRequest('GET', $path, $headers, serverParams: ['REMOTE_ADDR' => $ip]));
    }

    #[Test]
    public function a_new_bucket_is_full_and_each_take_spends_a_token(): void
    {
        $this->assertEquals(new RateLimitResult(true, 2), $this->storage->take('k', 3, 60));
        $this->assertEquals(new RateLimitResult(true, 1), $this->storage->take('k', 3, 60));
        $this->assertEquals(new RateLimitResult(true, 0), $this->storage->take('k', 3, 60));
        $this->assertEquals(new RateLimitResult(false, 0, 20), $this->storage->take('k', 3, 60));
    }

    #[Test]
    public function the_bucket_refills_little_by_little(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->storage->take('k', 5, 60);
        }

        $this->clock->advance(11);
        $this->assertEquals(new RateLimitResult(false, 0, 1), $this->storage->take('k', 5, 60));

        $this->clock->advance(1);
        $this->assertEquals(new RateLimitResult(true, 0), $this->storage->take('k', 5, 60));
        $this->assertFalse($this->storage->take('k', 5, 60)->allowed);
    }

    #[Test]
    public function the_bucket_never_holds_more_than_max(): void
    {
        $this->storage->take('k', 10, 60);

        // a limit that was lowered finds a bucket with more tokens than it holds
        $this->assertSame(2, $this->storage->take('k', 3, 60)->remaining);
    }

    #[Test]
    public function the_retry_after_is_rounded_up(): void
    {
        $this->storage->take('k', 1, 10);
        $this->clock->advance(2.5);

        $this->assertSame(8, $this->storage->take('k', 1, 10)->retryAfter);
    }

    #[Test]
    public function the_item_expires_when_the_bucket_would_be_full(): void
    {
        $this->storage->take('k', 3, 60);
        $this->assertSame($this->clock->timestamp() + 20, $this->pool->saved['k']['expiresAt']);

        $this->storage->take('k', 3, 60);
        $this->assertSame($this->clock->timestamp() + 40, $this->pool->saved['k']['expiresAt']);

        $this->clock->advance(40);
        $this->assertSame(2, $this->storage->take('k', 3, 60)->remaining);
    }

    #[Test]
    public function the_system_clock_is_used_by_default(): void
    {
        $storage = new CacheRateLimitStorage($this->pool);

        $this->assertTrue($storage->take('k', 1, 60)->allowed);
        $this->assertEqualsWithDelta(microtime(true), $this->pool->saved['k']['value'][1], 5);
    }

    #[Test]
    public function a_burst_of_max_passes_and_the_next_one_is_a_429(): void
    {
        $app = $this->appWithLimit($this->limit());

        foreach (['1', '0'] as $remaining) {
            $response = $this->get($app);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('2', $response->getHeaderLine('X-RateLimit-Limit'));
            $this->assertSame($remaining, $response->getHeaderLine('X-RateLimit-Remaining'));
            $this->assertFalse($response->hasHeader('Retry-After'));
        }

        $rejected = $this->get($app);
        $this->assertSame(429, $rejected->getStatusCode());
        $this->assertSame('30', $rejected->getHeaderLine('Retry-After'));
        $this->assertSame('2', $rejected->getHeaderLine('X-RateLimit-Limit'));
        $this->assertSame('0', $rejected->getHeaderLine('X-RateLimit-Remaining'));
        $this->assertSame('application/problem+json', $rejected->getHeaderLine('Content-Type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Too Many Requests","status":429}',
            (string) $rejected->getBody(),
        );
        $this->assertSame([], $this->logger->records);

        $this->clock->advance(30);
        $this->assertSame(200, $this->get($app)->getStatusCode());
    }

    #[Test]
    public function a_rejected_request_does_not_run_the_route(): void
    {
        $calls = 0;
        $app = $this->app();
        $app->route()->get('/limited', function () use (&$calls): array {
            $calls++;
            return [];
        })->middleware($this->limit(max: 1));

        $this->get($app);
        $this->get($app);

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function limits_with_different_names_do_not_share_tokens(): void
    {
        $app = $this->app();
        $app->route()->get('/a', fn() => [])->middleware($this->limit('a', 1));
        $app->route()->get('/b', fn() => [])->middleware($this->limit('b', 1));

        $this->assertSame(200, $this->get($app, '/a')->getStatusCode());
        $this->assertSame(200, $this->get($app, '/b')->getStatusCode());
        $this->assertSame(429, $this->get($app, '/a')->getStatusCode());
    }

    #[Test]
    public function the_same_name_on_two_routes_shares_the_tokens(): void
    {
        $app = $this->app();
        $app->route()->get('/a', fn() => [])->middleware($this->limit(max: 1));
        $app->route()->get('/b', fn() => [])->middleware($this->limit(max: 1));

        $this->assertSame(200, $this->get($app, '/a')->getStatusCode());
        $this->assertSame(429, $this->get($app, '/b')->getStatusCode());
    }

    #[Test]
    public function each_client_has_its_own_tokens(): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));

        $this->assertSame(200, $this->get($app)->getStatusCode());
        $this->assertSame(200, $this->get($app, ip: self::OTHER)->getStatusCode());
        $this->assertSame(429, $this->get($app)->getStatusCode());
    }

    #[Test]
    public function by_says_who_the_client_is(): void
    {
        $app = $this->appWithLimit(new RateLimit(
            $this->storage,
            'api',
            max: 1,
            perSeconds: 60,
            by: fn(ServerRequestInterface $request) => $request->getHeaderLine('X-User'),
        ));

        $this->assertSame(200, $this->get($app, headers: ['X-User' => 'ana'])->getStatusCode());
        $this->assertSame(429, $this->get($app, ip: self::OTHER, headers: ['X-User' => 'ana'])->getStatusCode());
        $this->assertSame(200, $this->get($app, headers: ['X-User' => 'eva'])->getStatusCode());
    }

    #[Test]
    public function behind_a_trusted_proxy_the_client_is_the_one_it_forwards(): void
    {
        $server = $_SERVER;
        $config = tempnam(sys_get_temp_dir(), 'touch') . '.yml';
        file_put_contents($config, "env: testing\ntrusted_proxies: 10.0.0.0/8\n");
        try {
            $statuses = [];
            foreach ([self::ANA, self::OTHER, self::ANA] as $client) {
                $_SERVER = [
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => '/limited',
                    'HTTP_HOST' => 'api.example.com',
                    'REMOTE_ADDR' => '10.0.0.1',
                    'HTTP_X_FORWARDED_FOR' => $client,
                ];
                $app = Application::create(new Kernel($config));
                $app->route()->get('/limited', fn() => [])->middleware($this->limit(max: 1));
                $request = $app->getContainer()->get(ServerRequestInterface::class);
                $statuses[] = $app->handle($request)->getStatusCode();
            }
        } finally {
            $_SERVER = $server;
            unlink($config);
            unlink(substr($config, 0, -4));
        }

        $this->assertSame([200, 200, 429], $statuses);
    }

    #[Test]
    public function a_group_shares_the_limit_among_its_routes(): void
    {
        $routes = function (RouteGroup $group): void {
            $group->get('/a', fn() => []);
            $group->get('/b', fn() => []);
        };
        $app = $this->app();
        $app->route()->group('/chained', $routes)->middleware($this->limit('chained', 1));
        $app->route()->group('/third', $routes, $this->limit('third', 1));

        foreach (['/chained', '/third'] as $prefix) {
            $this->assertSame(200, $this->get($app, "{$prefix}/a")->getStatusCode());
            $this->assertSame(429, $this->get($app, "{$prefix}/b")->getStatusCode());
        }
    }

    #[Test]
    public function a_route_without_it_is_not_limited(): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));
        $app->route()->get('/free', fn() => []);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->get($app, '/free');
            $this->assertSame(200, $response->getStatusCode());
            $this->assertFalse($response->hasHeader('X-RateLimit-Limit'));
            $this->assertFalse($response->hasHeader('X-RateLimit-Remaining'));
        }
        $this->assertSame([], $this->pool->saved);
    }

    public static function failingPools(): array
    {
        return [
            'it throws' => [true, true, 'cache down'],
            'it does not save' => [false, false, 'did not save it'],
        ];
    }

    #[Test]
    #[DataProvider('failingPools')]
    public function a_cache_that_fails_is_a_logged_500(bool $throws, bool $saves, string $message): void
    {
        $this->pool->throws = $throws;
        $this->pool->saves = $saves;

        $response = $this->get($this->appWithLimit($this->limit()));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString($message, $this->logger->records[0]['message']);
    }

    #[Test]
    public function the_cache_key_is_valid_and_does_not_show_the_client(): void
    {
        $this->get($this->appWithLimit($this->limit('a name {with} /reserved:characters@')), ip: self::ANA);

        $key = array_key_first($this->pool->saved);
        $this->assertMatchesRegularExpression('/^touch\.rate\.[0-9a-f]{32}$/', (string) $key);
        $this->assertStringNotContainsString(self::ANA, (string) $key);
    }

    public static function invalidArguments(): array
    {
        return [
            'empty name' => ['', 1, 1],
            'no requests' => ['api', 0, 1],
            'negative max' => ['api', -1, 1],
            'no period' => ['api', 1, 0],
            'too many requests' => ['api', 1_000_001, 1],
            'longer than a year' => ['api', 1, 31_536_001],
            'huge max' => ['api', PHP_INT_MAX, 1],
            'huge period' => ['api', 1, PHP_INT_MAX],
        ];
    }

    #[Test]
    #[DataProvider('invalidArguments')]
    public function invalid_arguments_fail_when_the_limit_is_made(string $name, int $max, int $perSeconds): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RateLimit($this->storage, $name, $max, $perSeconds);
    }

    #[Test]
    public function the_largest_allowed_numbers_are_accepted(): void
    {
        $response = $this->get($this->appWithLimit($this->limit(max: 1_000_000, perSeconds: 31_536_000)));

        $this->assertSame('999999', $response->getHeaderLine('X-RateLimit-Remaining'));
    }

    #[Test]
    public function the_storage_keeps_its_results_in_range_with_a_huge_max(): void
    {
        foreach ([60, PHP_INT_MAX] as $perSeconds) {
            $result = $this->storage->take("k{$perSeconds}", PHP_INT_MAX, $perSeconds);

            $this->assertTrue($result->allowed);
            $this->assertGreaterThan(0, $result->remaining);
            $this->assertLessThan(PHP_INT_MAX, $result->remaining);
            $this->assertGreaterThan($this->clock->timestamp(), $this->pool->saved["k{$perSeconds}"]['expiresAt']);
        }
    }

    #[Test]
    public function the_storage_keeps_its_waits_in_range_with_a_huge_period(): void
    {
        $this->assertEquals(new RateLimitResult(true, 0), $this->storage->take('k', 1, PHP_INT_MAX));
        $this->assertSame($this->clock->timestamp() + 31_536_000, $this->pool->saved['k']['expiresAt']);
        $this->assertEquals(new RateLimitResult(false, 0, 31_536_000), $this->storage->take('k', 1, PHP_INT_MAX));
    }

    #[Test]
    public function the_storage_rejects_numbers_below_one(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->storage->take('k', 0, 60);
    }

    public static function foreignValues(): array
    {
        return [
            'a string' => ['full'],
            'an int' => [7],
            'two strings' => [['x', 'y']],
            'two arrays' => [[[1], [2]]],
        ];
    }

    #[Test]
    #[DataProvider('foreignValues')]
    public function a_cached_value_that_is_not_a_bucket_counts_as_a_full_one(mixed $value): void
    {
        $this->pool->saved['k'] = ['value' => $value, 'expiresAt' => $this->clock->timestamp() + 60];

        $this->assertEquals(new RateLimitResult(true, 2), $this->storage->take('k', 3, 60));
    }

    #[Test]
    public function a_token_that_is_due_is_not_lost_to_the_error_of_a_float(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->storage->take('k', 3, 10);
        }
        $this->clock->advance(10 / 3);

        $this->assertEquals(new RateLimitResult(true, 0), $this->storage->take('k', 3, 10));
    }

    #[Test]
    public function a_clock_that_goes_back_gives_no_extra_tokens(): void
    {
        $this->storage->take('k', 2, 60);
        $this->clock->advance(-40);
        $this->assertEquals(new RateLimitResult(true, 0), $this->storage->take('k', 2, 60));
        $this->assertFalse($this->storage->take('k', 2, 60)->allowed);

        $this->clock->advance(40);
        $this->assertFalse($this->storage->take('k', 2, 60)->allowed);
    }

    public static function anonymous(): array
    {
        return ['null' => [null], 'empty' => ['']];
    }

    #[Test]
    #[DataProvider('anonymous')]
    public function without_a_client_from_by_the_client_is_the_ip(?string $client): void
    {
        $app = $this->appWithLimit(new RateLimit($this->storage, 'api', 1, 60, fn() => $client));

        $this->assertSame(200, $this->get($app)->getStatusCode());
        $this->assertSame(200, $this->get($app, ip: self::OTHER)->getStatusCode());
        $this->assertSame(429, $this->get($app)->getStatusCode());
    }

    #[Test]
    public function by_can_give_an_integer(): void
    {
        $app = $this->appWithLimit(new RateLimit($this->storage, 'api', 1, 60, fn() => 42));

        $this->assertSame(200, $this->get($app)->getStatusCode());
        $this->assertSame(429, $this->get($app, ip: self::OTHER)->getStatusCode());
    }

    public static function addressPairs(): array
    {
        return [
            'same /64' => ['2001:db8:1:2::1', '2001:db8:1:2:ffff:ffff:ffff:ffff', 429],
            'another /64' => ['2001:db8:1:2::1', '2001:db8:1:3::1', 200],
            'an IPv4 inside an IPv6' => ['::ffff:' . self::ANA, self::ANA, 429],
            'two IPv4 inside IPv6' => ['::ffff:' . self::ANA, '::ffff:' . self::OTHER, 200],
        ];
    }

    #[Test]
    #[DataProvider('addressPairs')]
    public function an_ipv6_client_counts_by_its_64_prefix(string $first, string $second, int $status): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));

        $this->assertSame(200, $this->get($app, ip: $first)->getStatusCode());
        $this->assertSame($status, $this->get($app, ip: $second)->getStatusCode());
    }

    #[Test]
    public function a_request_of_another_class_gets_the_ip_of_the_trusted_proxy(): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));
        $request = fn(string $client) => (new ServerRequest('GET', '/limited', serverParams: [
            'REMOTE_ADDR' => '10.0.0.1',
        ]))->withAttribute(TrustedProxies::CLIENT_IP, $client);

        $this->assertSame(200, $app->handle($request(self::ANA))->getStatusCode());
        $this->assertSame(200, $app->handle($request(self::OTHER))->getStatusCode());
        $this->assertSame(429, $app->handle($request(self::ANA))->getStatusCode());
    }

    #[Test]
    public function a_browser_gets_the_429_drawn_by_the_html_error_pages(): void
    {
        $pages = new ErrorPages();
        $app = $this->app([HtmlErrorRenderer::class => $pages]);
        $app->route()->get('/limited', fn() => [])->middleware($this->limit(max: 1));

        $this->get($app);
        $response = $this->get($app, headers: ['Accept' => 'text/html']);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('<h1>429</h1>', (string) $response->getBody());
        $this->assertSame('60', $response->getHeaderLine('Retry-After'));
        $this->assertSame('0', $response->getHeaderLine('X-RateLimit-Remaining'));
    }

    #[Test]
    public function an_automatic_options_is_not_counted(): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));
        $app->route()->group('/group', function (RouteGroup $group): void {
            $group->get('/a', fn() => []);
        }, $this->limit('group', 1));

        foreach (['/limited', '/group/a'] as $path) {
            $response = $app->handle(new ServerRequest('OPTIONS', $path));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertTrue($response->hasHeader('Allow'));
            $this->assertFalse($response->hasHeader('X-RateLimit-Limit'));
        }
        $this->assertSame([], $this->pool->saved);
    }

    #[Test]
    public function a_head_request_is_counted(): void
    {
        $app = $this->appWithLimit($this->limit(max: 1));

        $head = $app->handle(new ServerRequest('HEAD', '/limited', serverParams: ['REMOTE_ADDR' => self::ANA]));

        $this->assertSame(200, $head->getStatusCode());
        $this->assertSame('0', $head->getHeaderLine('X-RateLimit-Remaining'));
        $this->assertSame(429, $this->get($app)->getStatusCode());
    }
}
