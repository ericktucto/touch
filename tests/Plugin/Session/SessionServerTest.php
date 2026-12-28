<?php

namespace Touch\Tests\Plugin\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;
use Touch\Tests\Plugin\Fixtures\Session\SessionDirectory;

/**
 * End to end: real requests, cookies and session files, of PHP's sessions and of the ones in a cache. It cannot be done
 * in process, where PHPUnit's own output counts as headers already sent and PHP does not open sessions.
 */
class SessionServerTest extends TestCase
{
    use SessionDirectory;

    private const string FIXTURE = __DIR__ . '/../Fixtures/SessionServer';

    /** @var list<BuiltInServer> */
    private array $servers = [];
    private string $sessions;
    private ?string $sessionPath = null;

    protected function setUp(): void
    {
        $this->sessions = sys_get_temp_dir() . '/touch-sessions-' . bin2hex(random_bytes(6));
        mkdir($this->sessions, 0o700);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->servers = [];
        self::removeDirectory($this->sessions);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $phpOptions
     */
    private function server(
        array $options = [],
        array $phpOptions = [],
        string $twig = '',
        bool $errorPages = false,
        string $clockwork = '',
        bool $trustedProxy = false,
    ): BuiltInServer {
        putenv('TOUCH_SESSION_TRUSTED_PROXY=' . ($trustedProxy ? '1' : ''));
        putenv("TOUCH_SESSION_CLOCKWORK={$clockwork}");
        putenv("TOUCH_SESSION_CLOCKWORK_DIR={$this->sessions}/clockwork");
        putenv("TOUCH_SESSION_TWIG={$twig}");
        putenv('TOUCH_SESSION_ERROR_PAGES=' . ($errorPages ? '1' : ''));
        putenv('TOUCH_SESSION_DIR=' . ($this->sessionPath ?? $this->sessions));
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) $options));
        try {
            return $this->servers[] = BuiltInServer::start(self::FIXTURE, ['output_buffering=0', ...$phpOptions]);
        } finally {
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_OPTIONS');
            putenv('TOUCH_SESSION_TWIG');
            putenv('TOUCH_SESSION_ERROR_PAGES');
            putenv('TOUCH_SESSION_CLOCKWORK');
            putenv('TOUCH_SESSION_CLOCKWORK_DIR');
            putenv('TOUCH_SESSION_TRUSTED_PROXY');
        }
    }

    /** @return list<string> */
    private function sessionFiles(): array
    {
        return self::storedSessions($this->sessions);
    }

    /** The `name=value` pair of the only cookie of the response. */
    private function cookie(BuiltInServerResponse $response): string
    {
        $cookies = $response->headerValues('Set-Cookie');
        $this->assertCount(1, $cookies, $response->body);
        return explode(';', $cookies[0])[0];
    }

    private function get(BuiltInServer $server, string $path, string $cookie = ''): BuiltInServerResponse
    {
        return $server->request('GET', $path, $cookie === '' ? [] : ["Cookie: {$cookie}"]);
    }

    private function post(BuiltInServer $server, string $path, string $cookie = ''): BuiltInServerResponse
    {
        return $server->request('POST', $path, $cookie === '' ? [] : ["Cookie: {$cookie}"]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function stores(): array
    {
        return ['PHP sessions' => [[]], 'cache' => [self::CACHE]];
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function persistences(): array
    {
        return [
            'locking' => [[]],
            'non_locking' => [['persistence' => ['ext' => ['non_locking' => true]]]],
            'cache' => [self::CACHE],
        ];
    }

    #[Test]
    #[DataProvider('persistences')]
    public function the_session_lasts_between_requests(array $options): void
    {
        $server = $this->server($options);

        $first = $this->get($server, '/visits');
        $this->assertSame(['visits' => 1], $first->json());
        $cookie = $this->cookie($first);
        $this->assertStringStartsWith('PHPSESSID=', $cookie);
        $header = $first->header('Set-Cookie');
        $this->assertStringContainsString('HttpOnly', $header);
        $this->assertStringContainsString('SameSite=Lax', $header);
        $this->assertStringContainsString('Path=/', $header);
        $this->assertStringNotContainsString('Secure', $header);

        $second = $this->get($server, '/visits', $cookie);
        $this->assertSame(['visits' => 2], $second->json());
    }

    #[Test]
    #[DataProvider('stores')]
    public function cookie_secure_auto_follows_the_scheme_of_a_trusted_proxy(array $store): void
    {
        $proxied = $this->server($store, trustedProxy: true);

        $https = $proxied->request('GET', '/visits', ['X-Forwarded-Proto: https']);
        $http = $proxied->request('GET', '/visits', ['X-Forwarded-Proto: http']);
        $untrusted = $this->server($store)->request('GET', '/visits', ['X-Forwarded-Proto: https']);

        $this->assertStringContainsString('; Secure', $https->header('Set-Cookie'));
        $this->assertStringNotContainsString('Secure', $http->header('Set-Cookie'));
        $this->assertStringNotContainsString('Secure', $untrusted->header('Set-Cookie'));
    }

    #[Test]
    #[DataProvider('stores')]
    public function an_unchanged_session_sends_no_cookie(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/me', $cookie);

        $this->assertSame(['user' => 'erick'], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_route_without_session_gets_no_cookie_and_creates_no_file(array $store): void
    {
        $response = $this->get($this->server($store), '/plain');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_route_without_session_does_not_open_the_one_of_the_cookie(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->post($server, '/login'));
        [$file] = $this->sessionFiles();
        touch($file, time() - 100);
        clearstatcache();
        $modified = filemtime($file);

        $response = $this->get($server, '/plain', $cookie);

        clearstatcache();
        $this->assertSame(['status' => PHP_SESSION_NONE], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame($modified, filemtime($file));
    }

    #[Test]
    #[DataProvider('persistences')]
    public function login_changes_the_id_and_the_old_one_is_useless(array $options): void
    {
        $server = $this->server($options);
        $before = $this->cookie($this->get($server, '/visits'));

        $after = $this->cookie($this->post($server, '/login', $before));

        $this->assertNotSame($before, $after);
        $this->assertSame(['user' => 'erick'], $this->get($server, '/me', $after)->json());
        $this->assertSame(['visits' => 1], $this->get($server, '/visits', $before)->json());
    }

    #[Test]
    #[DataProvider('persistences')]
    public function logout_removes_the_data(array $options): void
    {
        $server = $this->server($options);
        $logged = $this->cookie($this->post($server, '/login'));

        $anonymous = $this->cookie($this->post($server, '/logout', $logged));

        $this->assertNotSame($logged, $anonymous);
        $this->assertSame(['user' => null], $this->get($server, '/me', $anonymous)->json());
        $this->assertSame(['user' => null], $this->get($server, '/me', $logged)->json());
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_flash_message_lasts_for_the_next_request_that_uses_the_session(array $store): void
    {
        $server = $this->server($store);

        $redirect = $this->post($server, '/flash');
        $this->assertSame(303, $redirect->status);
        $this->assertSame('/flash', $redirect->header('Location'));
        $cookie = $this->cookie($redirect);

        $this->get($server, '/plain', $cookie);
        $this->assertSame(['notice' => 'Saved'], $this->get($server, '/flash', $cookie)->json());
        $this->assertSame(['notice' => null], $this->get($server, '/flash', $cookie)->json());
    }

    #[Test]
    #[DataProvider('persistences')]
    public function a_request_that_uses_the_session_consumes_the_flash_message(array $options): void
    {
        $server = $this->server($options);
        $cookie = $this->cookie($this->post($server, '/flash'));

        $this->get($server, '/me', $cookie);

        $this->assertSame(['notice' => null], $this->get($server, '/flash', $cookie)->json());
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_route_that_reads_the_session_sends_the_cache_headers(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/me', $cookie);

        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame('no-store, no-cache, must-revalidate', $response->header('Cache-Control'));
        $this->assertSame('no-cache', $response->header('Pragma'));
        $this->assertTrue($response->hasHeader('Expires'));
        $this->assertSame(
            'no-store, no-cache, must-revalidate',
            $this->get($server, '/me')->header('Cache-Control'),
        );
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_route_without_session_gets_no_cache_headers(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/plain', $cookie);

        $this->assertFalse($response->hasHeader('Cache-Control'));
        $this->assertFalse($response->hasHeader('Pragma'));
        $this->assertFalse($response->hasHeader('Expires'));
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_cache_headers_of_the_response_are_kept(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/cached', $cookie);

        $this->assertSame(['public, max-age=60'], $response->headerValues('Cache-Control'));
        $this->assertFalse($response->hasHeader('Pragma'));
    }

    #[Test]
    #[DataProvider('persistences')]
    public function an_unknown_id_is_replaced_when_the_route_writes(array $options): void
    {
        $server = $this->server($options);
        $unknown = 'PHPSESSID=' . str_repeat('a', 32);

        $response = $this->get($server, '/visits', $unknown);
        $cookie = $this->cookie($response);

        $this->assertNotSame($unknown, $cookie);
        $this->assertSame(['visits' => 2], $this->get($server, '/visits', $cookie)->json());
        $this->assertCount(1, $this->sessionFiles());
    }

    #[Test]
    #[DataProvider('persistences')]
    public function an_unknown_id_leaves_nothing_when_the_route_only_reads(array $options): void
    {
        $response = $this->get($this->server($options), '/me', 'PHPSESSID=' . str_repeat('a', 32));

        $this->assertSame(['user' => null], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_cookie_is_secure_on_https(array $store): void
    {
        $response = $this->server($store)->request('GET', '/visits', ['X-Test-Https: 1']);

        $this->assertStringContainsString('Secure', $response->header('Set-Cookie'));
    }

    #[Test]
    #[DataProvider('stores')]
    public function cookie_secure_can_be_turned_off(array $store): void
    {
        $server = $this->server(['cookie_secure' => false, ...$store]);

        $response = $server->request('GET', '/visits', ['X-Test-Https: 1']);

        $this->assertTrue($response->hasHeader('Set-Cookie'));
        $this->assertStringNotContainsString('Secure', $response->header('Set-Cookie'));
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_name_option_names_the_cookie(array $store): void
    {
        $server = $this->server(['name' => 'touch', ...$store]);

        $cookie = $this->cookie($this->get($server, '/visits'));

        $this->assertStringStartsWith('touch=', $cookie);
        $this->assertSame(['visits' => 2], $this->get($server, '/visits', $cookie)->json());
    }

    /** @return array<string, array{string, bool}> */
    public static function outputBeforeTheSession(): array
    {
        return [
            'write without cookie' => ['/echo-then-write', false],
            'write with cookie' => ['/echo-then-write', true],
            'read with cookie' => ['/echo-then-read', true],
        ];
    }

    #[Test]
    #[DataProvider('outputBeforeTheSession')]
    public function output_before_the_session_is_an_error(string $path, bool $withCookie): void
    {
        $server = $this->server();
        $cookie = $withCookie ? $this->cookie($this->get($server, '/visits')) : '';

        $this->get($server, $path, $cookie);

        $this->assertMatchesRegularExpression(
            '/The session cannot be used: output already started in .*index\.php:\d+/',
            $server->log(),
        );
    }

    #[Test]
    #[DataProvider('stores')]
    public function output_in_a_route_without_session_is_not_an_error(array $store): void
    {
        $server = $this->server($store);
        $cookie = $this->cookie($this->get($server, '/visits'));

        $response = $this->get($server, '/echo-only', $cookie);

        $this->assertSame(200, $response->status);
        $this->assertStringNotContainsString('The session cannot be used', $server->log());
    }

    #[Test]
    public function a_request_that_fails_does_not_leave_the_session_open(): void
    {
        $server = $this->server();
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/failed-request', $cookie);

        $this->assertStringEndsWith(' status=' . PHP_SESSION_NONE . ' data=[]', $response->body);
        $this->assertStringContainsString('The session cannot be used', $server->log());
        $this->assertSame(['user' => 'erick'], $this->get($server, '/me', $cookie)->json());
    }

    /** @return array<string, array{string, bool, array<string, mixed>, string}> */
    public static function brokenSavePath(): array
    {
        $cases = [
            'writing' => ['/visits', false, 'saved'],
            'writing with a cookie' => ['/visits', true, 'opened'],
            'reading with a cookie' => ['/me', true, 'opened'],
        ];
        $data = [];
        foreach ($cases as $name => [$path, $withCookie, $action]) {
            $data[$name] = [$path, $withCookie, [], "{$action}: session_start()"];
            $data["{$name}, cache"] = [$path, $withCookie, self::CACHE, "{$action}: Connection refused"];
        }
        return $data;
    }

    #[Test]
    #[DataProvider('brokenSavePath')]
    public function a_session_that_cannot_be_opened_or_saved_is_an_error(
        string $path,
        bool $withCookie,
        array $store,
        string $error,
    ): void {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server($store);

        $response = $this->get($server, $path, $withCookie ? 'PHPSESSID=' . str_repeat('a', 32) : '');

        $this->assertSame(500, $response->status);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertStringContainsString("The session could not be {$error}", $server->log());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function clockworkOrders(): array
    {
        return [
            'Clockwork registered before the sessions' => ['before', []],
            'Clockwork registered after the sessions' => ['after', []],
            'Clockwork registered before the sessions, cache' => ['before', self::CACHE],
            'Clockwork registered after the sessions, cache' => ['after', self::CACHE],
        ];
    }

    #[Test]
    #[DataProvider('clockworkOrders')]
    public function clockwork_records_the_500_of_a_session_that_could_not_be_saved(string $order, array $store): void
    {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server($store, clockwork: $order);

        $response = $this->get($server, '/visits');

        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('The session could not be saved', $server->log());
        $records = array_map(
            fn(string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
            glob("{$this->sessions}/clockwork/*.json") ?: [],
        );
        $this->assertSame(['/visits'], array_column($records, 'uri'));
        $this->assertSame([500], array_column($records, 'responseStatus'));
        $this->assertSame($records[0]['id'], $response->header('X-Clockwork-Id'));
    }

    #[Test]
    #[DataProvider('stores')]
    #[Group('twig')]
    public function an_error_page_drawn_after_the_session_is_closed_has_an_empty_token(array $store): void
    {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server($store, twig: 'after', errorPages: true);

        $response = $server->request('GET', '/visits', ['Accept: text/html']);

        $this->assertSame(500, $response->status);
        $this->assertStringStartsWith('text/html', $response->header('Content-Type'), $response->body);
        $this->assertStringContainsString('<meta name="csrf-token" content="">', $response->body);
        $this->assertStringContainsString('<form method="post" action="/logout"><button>', $response->body);
        $this->assertStringContainsString('The session could not be saved', $server->log());
        $this->assertStringNotContainsString('HTML error page failed', $server->log());
    }

    #[Test]
    #[DataProvider('stores')]
    public function an_empty_cookie_does_not_count_as_one(array $store): void
    {
        $response = $this->get($this->server($store), '/echo-then-read', 'PHPSESSID=');

        $this->assertSame('early{"user":null}', $response->body);
    }

    #[Test]
    public function a_process_that_serves_many_requests_keeps_them_apart(): void
    {
        $response = $this->get($this->server(), '/two-requests');

        $this->assertSame(['second' => ['user' => null], 'strict' => '1'], $response->json());
    }

    #[Test]
    #[DataProvider('stores')]
    public function session_auto_start_is_rejected(array $store): void
    {
        $server = $this->server($store, ['session.auto_start=1']);

        $this->get($server, '/plain');

        $this->assertStringContainsString('session.auto_start turned off', $server->log());
    }

    /** @return array<string, array{string}> */
    public static function idsThatAreNotOfTheCache(): array
    {
        return ['made up' => [str_repeat('a', 32)], 'forbidden in a PSR-6 key' => ['{}()/\\@:']];
    }

    #[Test]
    #[DataProvider('idsThatAreNotOfTheCache')]
    public function an_id_that_is_not_in_the_cache_is_as_no_cookie(string $id): void
    {
        $server = $this->server(self::CACHE);

        $read = $this->get($server, '/me', "PHPSESSID={$id}");
        $this->assertSame(200, $read->status, $server->log());
        $this->assertSame(['user' => null], $read->json());
        $this->assertFalse($read->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());

        $written = $this->get($server, '/visits', "PHPSESSID={$id}");
        $this->assertSame(200, $written->status, $server->log());
        $this->assertMatchesRegularExpression('/^PHPSESSID=[0-9a-f]{32}$/', $this->cookie($written));
        $this->assertNotSame("PHPSESSID={$id}", $this->cookie($written));
    }

    /** As two requests in parallel: the second still has the cookie from before the change of the first. */
    #[Test]
    public function a_change_in_the_cache_without_regenerate_keeps_the_session_of_the_cookie(): void
    {
        $server = $this->server(self::CACHE);
        $logged = $this->cookie($this->post($server, '/login'));

        $first = $this->get($server, '/visits', $logged);
        $second = $this->get($server, '/visits', $logged);

        $this->assertSame($logged, $this->cookie($first));
        $this->assertSame(['visits' => 1], $first->json());
        $this->assertSame(['visits' => 2], $second->json());
        $this->assertSame(['user' => 'erick'], $this->get($server, '/me', $logged)->json());
    }

    /** A real failure of symfony/cache: a file where its directory has to be. It reads a miss and saves nothing. */
    #[Test]
    public function a_session_that_the_cache_does_not_save_is_a_500_without_cookie(): void
    {
        file_put_contents("{$this->sessions}/cache", '');
        $server = $this->server(self::CACHE);

        $response = $this->get($server, '/visits');

        $this->assertSame(500, $response->status);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertStringContainsString(
            'The session could not be saved: the cache pool did not save it',
            $server->log(),
        );
    }

    /** @return array<string, array{string}> */
    public static function waysToEmptyTheSession(): array
    {
        return ['clear()' => ['/clear'], 'a logout' => ['/logout']];
    }

    #[Test]
    #[DataProvider('waysToEmptyTheSession')]
    public function an_emptied_session_is_deleted_from_the_cache(string $path): void
    {
        $server = $this->server(self::CACHE);
        $logged = $this->cookie($this->post($server, '/login'));
        $this->assertCount(1, $this->sessionFiles());

        $response = $this->post($server, $path, $logged);

        $this->assertSame('PHPSESSID=', $this->cookie($response));
        $this->assertStringContainsString('Max-Age=-', $response->header('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());
        $this->assertSame(['user' => null], $this->get($server, '/me', $logged)->json());
    }

    /** Unlike PHP's sessions, the cache saves them: only the headers, with the cookie, are lost. */
    #[Test]
    public function output_before_the_response_loses_the_cookie_but_not_the_session(): void
    {
        $server = $this->server(self::CACHE);
        $lost = 'the status and headers of the response could not be sent';

        $new = $this->get($server, '/echo-then-write');

        $this->assertSame(200, $new->status);
        $this->assertStringStartsWith('early', $new->body);
        $this->assertFalse($new->hasHeader('Set-Cookie'));
        $this->assertCount(1, $this->sessionFiles());
        $this->assertStringContainsString($lost, $server->log());

        $logged = $this->cookie($this->post($server, '/login'));
        $this->assertSame('early[]', $this->get($server, '/read-echo-write', $logged)->body);
        $this->assertSame(['user' => 'other'], $this->get($server, '/me', $logged)->json());
    }

    #[Test]
    public function the_cache_does_not_turn_strict_mode_on(): void
    {
        $server = $this->server(self::CACHE, ['session.use_strict_mode=0']);
        $response = $this->get($server, '/two-requests');
        $this->assertSame(['second' => ['user' => null], 'strict' => '0'], $response->json());
    }
}
