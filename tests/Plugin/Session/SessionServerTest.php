<?php

namespace Touch\Tests\Plugin\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;

/**
 * End to end: real requests, cookies and session files. It cannot be done in process, where PHPUnit's own output
 * counts as headers already sent and PHP does not open sessions.
 */
class SessionServerTest extends TestCase
{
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
        array_map('unlink', $this->sessionFiles());
        $clockwork = "{$this->sessions}/clockwork";
        if (is_dir($clockwork)) {
            foreach (array_diff(scandir($clockwork) ?: [], ['.', '..']) as $file) {
                unlink("{$clockwork}/{$file}");
            }
            rmdir($clockwork);
        }
        rmdir($this->sessions);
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
    ): BuiltInServer {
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
        }
    }

    /** @return list<string> */
    private function sessionFiles(): array
    {
        return glob("{$this->sessions}/sess_*") ?: [];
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
    public static function lockingModes(): array
    {
        return [
            'locking' => [[]],
            'non_locking' => [['persistence' => ['ext' => ['non_locking' => true]]]],
        ];
    }

    #[Test]
    #[DataProvider('lockingModes')]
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
    public function an_unchanged_session_sends_no_cookie(): void
    {
        $server = $this->server();
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/me', $cookie);

        $this->assertSame(['user' => 'erick'], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    public function a_route_without_session_gets_no_cookie_and_creates_no_file(): void
    {
        $response = $this->get($this->server(), '/plain');

        $this->assertSame(200, $response->status);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());
    }

    #[Test]
    public function a_route_without_session_does_not_open_the_one_of_the_cookie(): void
    {
        $server = $this->server();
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
    #[DataProvider('lockingModes')]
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
    #[DataProvider('lockingModes')]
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
    public function a_flash_message_lasts_for_the_next_request_that_uses_the_session(): void
    {
        $server = $this->server();

        $redirect = $this->post($server, '/flash');
        $this->assertSame(303, $redirect->status);
        $this->assertSame('/flash', $redirect->header('Location'));
        $cookie = $this->cookie($redirect);

        $this->get($server, '/plain', $cookie);
        $this->assertSame(['notice' => 'Saved'], $this->get($server, '/flash', $cookie)->json());
        $this->assertSame(['notice' => null], $this->get($server, '/flash', $cookie)->json());
    }

    #[Test]
    #[DataProvider('lockingModes')]
    public function a_request_that_uses_the_session_consumes_the_flash_message(array $options): void
    {
        $server = $this->server($options);
        $cookie = $this->cookie($this->post($server, '/flash'));

        $this->get($server, '/me', $cookie);

        $this->assertSame(['notice' => null], $this->get($server, '/flash', $cookie)->json());
    }

    #[Test]
    public function a_route_that_reads_the_session_sends_the_cache_headers(): void
    {
        $server = $this->server();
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
    public function a_route_without_session_gets_no_cache_headers(): void
    {
        $server = $this->server();
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/plain', $cookie);

        $this->assertFalse($response->hasHeader('Cache-Control'));
        $this->assertFalse($response->hasHeader('Pragma'));
        $this->assertFalse($response->hasHeader('Expires'));
    }

    #[Test]
    public function the_cache_headers_of_the_response_are_kept(): void
    {
        $server = $this->server();
        $cookie = $this->cookie($this->post($server, '/login'));

        $response = $this->get($server, '/cached', $cookie);

        $this->assertSame(['public, max-age=60'], $response->headerValues('Cache-Control'));
        $this->assertFalse($response->hasHeader('Pragma'));
    }

    #[Test]
    #[DataProvider('lockingModes')]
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
    #[DataProvider('lockingModes')]
    public function an_unknown_id_leaves_nothing_when_the_route_only_reads(array $options): void
    {
        $response = $this->get($this->server($options), '/me', 'PHPSESSID=' . str_repeat('a', 32));

        $this->assertSame(['user' => null], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame([], $this->sessionFiles());
    }

    #[Test]
    public function the_cookie_is_secure_on_https(): void
    {
        $response = $this->server()->request('GET', '/visits', ['X-Test-Https: 1']);

        $this->assertStringContainsString('Secure', $response->header('Set-Cookie'));
    }

    #[Test]
    public function cookie_secure_can_be_turned_off(): void
    {
        $server = $this->server(['cookie_secure' => false]);

        $response = $server->request('GET', '/visits', ['X-Test-Https: 1']);

        $this->assertTrue($response->hasHeader('Set-Cookie'));
        $this->assertStringNotContainsString('Secure', $response->header('Set-Cookie'));
    }

    #[Test]
    public function the_name_option_names_the_cookie(): void
    {
        $server = $this->server(['name' => 'touch']);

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
    public function output_in_a_route_without_session_is_not_an_error(): void
    {
        $server = $this->server();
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

    /** @return array<string, array{string, string, bool}> */
    public static function brokenSavePath(): array
    {
        return [
            'writing' => ['/visits', 'saved', false],
            'writing with a cookie' => ['/visits', 'opened', true],
            'reading with a cookie' => ['/me', 'opened', true],
        ];
    }

    #[Test]
    #[DataProvider('brokenSavePath')]
    public function a_session_that_php_cannot_open_or_save_is_an_error(
        string $path,
        string $action,
        bool $withCookie,
    ): void {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server();

        $response = $this->get($server, $path, $withCookie ? 'PHPSESSID=' . str_repeat('a', 32) : '');

        $this->assertSame(500, $response->status);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertStringContainsString("The session could not be {$action}: session_start()", $server->log());
    }

    /** @return array<string, array{string}> */
    public static function clockworkOrders(): array
    {
        return [
            'Clockwork registered before the sessions' => ['before'],
            'Clockwork registered after the sessions' => ['after'],
        ];
    }

    #[Test]
    #[DataProvider('clockworkOrders')]
    public function clockwork_records_the_500_of_a_session_that_could_not_be_saved(string $order): void
    {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server(clockwork: $order);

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
    #[Group('twig')]
    public function an_error_page_drawn_after_the_session_is_closed_has_an_empty_token(): void
    {
        $this->sessionPath = "{$this->sessions}/missing";
        $server = $this->server(twig: 'after', errorPages: true);

        $response = $server->request('GET', '/visits', ['Accept: text/html']);

        $this->assertSame(500, $response->status);
        $this->assertStringStartsWith('text/html', $response->header('Content-Type'), $response->body);
        $this->assertStringContainsString('<meta name="csrf-token" content="">', $response->body);
        $this->assertStringContainsString('<form method="post" action="/logout"><button>', $response->body);
        $this->assertStringContainsString('The session could not be saved', $server->log());
        $this->assertStringNotContainsString('HTML error page failed', $server->log());
    }

    #[Test]
    public function an_empty_cookie_does_not_count_as_one(): void
    {
        $response = $this->get($this->server(), '/echo-then-read', 'PHPSESSID=');

        $this->assertSame('early{"user":null}', $response->body);
    }

    #[Test]
    public function a_process_that_serves_many_requests_keeps_them_apart(): void
    {
        $response = $this->get($this->server(), '/two-requests');

        $this->assertSame(['second' => ['user' => null], 'strict' => '1'], $response->json());
    }

    #[Test]
    public function session_auto_start_is_rejected(): void
    {
        $server = $this->server(phpOptions: ['session.auto_start=1']);

        $this->get($server, '/plain');

        $this->assertStringContainsString('session.auto_start turned off', $server->log());
    }
}
