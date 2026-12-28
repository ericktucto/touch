<?php

namespace Touch\Tests\Plugin\Session;

use DI\Container;
use GuzzleHttp\Psr7\ServerRequest;
use Mezzio\Session\Ext\PhpSessionPersistence;
use Mezzio\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Touch\Plugin\Session\Middleware;
use Touch\Plugin\Session\Persistence;
use Touch\Plugin\Session\RequestHolder;
use Touch\Plugin\Session\SessionReport;
use Touch\Plugin\Session\SessionReporter;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;
use Touch\Tests\Plugin\Fixtures\Session\SessionDirectory;

/** What SessionReporter gives its listeners, end to end: the fixture writes each report to a file. */
class SessionReportTest extends TestCase
{
    use SessionDirectory;

    private const string FIXTURE = __DIR__ . '/../Fixtures/SessionServer';

    /** The report of a request that did not open the session, with the locking of PHP. */
    private const array NOT_OPENED = [
        'opened' => false,
        'changed' => false,
        'failed' => false,
        'regenerated' => false,
        'id' => '',
        'nonLocking' => false,
        'before' => [],
        'after' => [],
        'flashNow' => [],
        'flashNext' => [],
        'formNow' => null,
        'formNext' => null,
    ];

    private ?BuiltInServer $server = null;
    private string $sessions;
    private string $reports;

    protected function setUp(): void
    {
        $this->sessions = sys_get_temp_dir() . '/touch-reports-' . bin2hex(random_bytes(6));
        mkdir($this->sessions, 0o700);
        $this->reports = "{$this->sessions}/reports.jsonl";
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        self::removeDirectory($this->sessions);
    }

    /** @param array<string, mixed> $options */
    private function server(array $options = [], ?string $savePath = null): BuiltInServer
    {
        putenv('TOUCH_SESSION_DIR=' . ($savePath ?? $this->sessions));
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) $options));
        putenv("TOUCH_SESSION_REPORTS={$this->reports}");
        try {
            return $this->server = BuiltInServer::start(self::FIXTURE, ['output_buffering=0']);
        } finally {
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_OPTIONS');
            putenv('TOUCH_SESSION_REPORTS');
        }
    }

    /** @return list<array<string, mixed>> the reports since the last call */
    private function reports(): array
    {
        $lines = is_file($this->reports) ? (array) file($this->reports, FILE_IGNORE_NEW_LINES) : [];
        if ($lines !== []) {
            unlink($this->reports);
        }

        return array_map(fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }

    /** @return array<string, mixed> the only report since the last call */
    private function report(): array
    {
        $reports = $this->reports();
        $this->assertCount(1, $reports);

        return $reports[0];
    }

    private function request(string $method, string $path, string $cookie = ''): BuiltInServerResponse
    {
        $this->assertNotNull($this->server);

        return $this->server->request($method, $path, $cookie === '' ? [] : ["Cookie: {$cookie}"]);
    }

    private function cookie(BuiltInServerResponse $response): string
    {
        return explode(';', $response->header('Set-Cookie'))[0];
    }

    private function idOf(string $cookie): string
    {
        return explode('=', $cookie, 2)[1];
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function lockingModes(): array
    {
        return [
            'locking' => [[], false],
            'non_locking' => [['persistence' => ['ext' => ['non_locking' => true]]], true],
            'cache' => [self::CACHE, true],
        ];
    }

    #[Test]
    #[DataProvider('lockingModes')]
    public function a_login_reports_the_new_id_the_data_and_the_flash(array $options, bool $nonLocking): void
    {
        $this->server($options);
        $old = $this->cookie($this->request('GET', '/visits'));
        $this->reports();

        $cookie = $this->cookie($this->request('POST', '/sign-in', $old));

        $this->assertNotSame($old, $cookie);
        $this->assertSame([
            'opened' => true,
            'changed' => true,
            'failed' => false,
            'regenerated' => true,
            'id' => $this->idOf($cookie),
            'nonLocking' => $nonLocking,
            'before' => ['visits' => 1],
            'after' => ['visits' => 1, 'user_id' => 7],
            'flashNow' => [],
            'flashNext' => ['notice' => 'Welcome'],
            'formNow' => null,
            'formNext' => null,
        ], $this->report());

        $this->request('GET', '/flash', $cookie);

        $next = $this->report();
        $this->assertSame(['notice' => 'Welcome'], $next['flashNow']);
        $this->assertSame([], $next['flashNext']);
        $this->assertSame($this->idOf($cookie), $next['id']);
        $this->assertSame(['visits' => 1, 'user_id' => 7], $next['before']);
        $this->assertSame($next['before'], $next['after']);
        $this->assertFalse($next['failed']);
        $this->assertFalse($next['regenerated']);
    }

    #[Test]
    public function a_login_without_a_cookie_reports_the_id_of_the_new_session(): void
    {
        $this->server();

        $cookie = $this->cookie($this->request('POST', '/sign-in'));

        $report = $this->report();
        $this->assertTrue($report['regenerated']);
        $this->assertFalse($report['failed']);
        $this->assertSame([], $report['before']);
        $this->assertSame($this->idOf($cookie), $report['id']);
    }

    /** @return array<string, array{string}> */
    public static function cookiesWithoutSession(): array
    {
        return ['no cookie' => [''], 'unknown id' => ['PHPSESSID=' . str_repeat('b', 32)]];
    }

    #[Test]
    #[DataProvider('cookiesWithoutSession')]
    public function a_read_without_a_session_behind_reports_no_id(string $cookie): void
    {
        $this->server();

        $this->request('GET', '/me', $cookie);

        $report = $this->report();
        $this->assertTrue($report['opened']);
        $this->assertFalse($report['changed']);
        $this->assertFalse($report['failed']);
        $this->assertSame('', $report['id']);
    }

    #[Test]
    public function a_session_that_is_only_read_is_unchanged(): void
    {
        $this->server();
        $cookie = $this->cookie($this->request('POST', '/login'));
        $this->reports();

        $this->request('GET', '/me', $cookie);

        $report = $this->report();
        $this->assertTrue($report['opened']);
        $this->assertFalse($report['changed']);
        $this->assertFalse($report['failed']);
        $this->assertSame($this->idOf($cookie), $report['id']);
        $this->assertSame(['user' => 'erick'], $report['after']);
    }

    #[Test]
    public function the_csrf_token_is_not_among_the_data(): void
    {
        $this->server();
        $cookie = $this->cookie($this->request('GET', '/form'));
        $created = $this->report();
        $this->request('GET', '/form', $cookie);
        $read = $this->report();

        $this->assertTrue($created['changed']);
        $this->assertSame([], $created['after']);
        $this->assertSame([], $read['before']);
        $this->assertSame([], $read['after']);
    }

    #[Test]
    public function a_route_without_session_neither_opens_it_nor_ages_the_flash(): void
    {
        $this->server();
        $cookie = $this->cookie($this->request('POST', '/sign-in'));
        $this->reports();

        $response = $this->request('GET', '/plain', $cookie);

        $this->assertSame(['status' => PHP_SESSION_NONE], $response->json());
        $this->assertFalse($response->hasHeader('Set-Cookie'));
        $this->assertSame(self::NOT_OPENED, $this->report());
        $this->assertSame(['notice' => 'Welcome'], $this->request('GET', '/flash', $cookie)->json());
    }

    #[Test]
    public function a_process_that_serves_many_requests_does_not_report_the_id_of_the_previous_one(): void
    {
        $this->server();

        $this->request('GET', '/two-requests');

        [$login, $anonymous] = $this->reports();
        $this->assertNotSame('', $login['id']);
        $this->assertSame('', $anonymous['id']);
        $this->assertSame([], $anonymous['before']);
        $this->assertSame([], $anonymous['after']);
    }

    #[Test]
    public function a_logout_reports_what_it_emptied(): void
    {
        $this->server();
        $old = $this->cookie($this->request('POST', '/login'));
        $this->reports();

        $cookie = $this->cookie($this->request('POST', '/logout', $old));

        $report = $this->report();
        $this->assertSame(['user' => 'erick'], $report['before']);
        $this->assertSame([], $report['after']);
        $this->assertTrue($report['regenerated']);
        $this->assertFalse($report['failed']);
        $this->assertSame($this->idOf($cookie), $report['id']);
        $this->assertNotSame($this->idOf($old), $report['id']);
    }

    #[Test]
    public function a_client_whose_cookie_is_deleted_has_no_id(): void
    {
        $this->server(['persistence' => ['ext' => ['delete_cookie_on_empty_session' => true]]]);
        $cookie = $this->cookie($this->request('POST', '/login'));
        $this->reports();

        $this->request('POST', '/logout', $cookie);

        $report = $this->report();
        $this->assertFalse($report['failed']);
        $this->assertSame('', $report['id']);
    }

    /** The router turns it into a 500 inside the sessions middleware, which saves the session as after any response. */
    #[Test]
    #[DataProvider('lockingModes')]
    public function a_route_that_throws_still_has_its_session_saved(array $options, bool $nonLocking): void
    {
        $this->server($options);
        $cookie = $this->cookie($this->request('POST', '/login'));
        $this->reports();

        $response = $this->request('GET', '/write-then-throw', $cookie);

        $this->assertSame(500, $response->status);
        $report = $this->report();
        $this->assertSame($nonLocking, $report['nonLocking']);
        $this->assertTrue($report['changed']);
        $this->assertFalse($report['failed']);
        $this->assertSame($this->idOf($cookie), $report['id']);
        $this->assertSame(['user' => 'erick'], $report['before']);
        $this->assertSame(['user' => 'other'], $report['after']);
        $this->assertSame(['notice' => 'Never read'], $report['flashNext']);
        $this->assertSame(['user' => 'other'], $this->request('GET', '/me', $cookie)->json());
    }

    /**
     * An exception that gets past the router: the middleware is called directly, in process, which PHP allows because
     * without a cookie no session is opened.
     */
    #[Test]
    public function a_request_whose_exception_reaches_the_middleware_is_reported_as_not_saved(): void
    {
        $reporter = new SessionReporter();
        $reports = [];
        $reporter->listen(function (SessionReport $report) use (&$reports): void {
            $reports[] = $report;
        });
        $middleware = new Middleware([], new RequestHolder(), $reporter, new Container());
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $request->getAttribute(SessionInterface::class)->set('user', 'erick');
                throw new RuntimeException('Failed');
            }
        };

        try {
            $middleware->process(new ServerRequest('GET', '/'), $handler);
            $this->fail('The exception has to go on');
        } catch (RuntimeException $exception) {
            $this->assertSame('Failed', $exception->getMessage());
        }

        $this->assertEquals(
            [new SessionReport(opened: true, changed: true, failed: true, after: ['user' => 'erick'])],
            $reports,
        );
    }

    #[Test]
    #[DataProvider('lockingModes')]
    public function a_session_that_cannot_be_written_has_failed(array $options, bool $nonLocking): void
    {
        $this->server($options, "{$this->sessions}/missing");

        $response = $this->request('GET', '/visits');

        $this->assertSame(500, $response->status);
        $report = $this->report();
        $this->assertSame($nonLocking, $report['nonLocking']);
        $this->assertTrue($report['opened']);
        $this->assertTrue($report['changed']);
        $this->assertTrue($report['failed']);
        $this->assertSame('', $report['id']);
        $this->assertSame(['visits' => 1], $report['after']);
    }

    #[Test]
    #[DataProvider('lockingModes')]
    public function a_session_that_cannot_be_saved_keeps_the_id_of_the_cookie(array $options, bool $nonLocking): void
    {
        $this->server($options);
        $cookie = $this->cookie($this->request('GET', '/visits'));
        $this->reports();
        $this->assertNotNull($this->server);

        $response = $this->server->request('GET', '/visits', ["Cookie: {$cookie}", 'X-Test-Write-Fails: 1']);

        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('The session could not be saved', $this->server->log());
        $report = $this->report();
        $this->assertSame($nonLocking, $report['nonLocking']);
        $this->assertTrue($report['opened']);
        $this->assertTrue($report['failed']);
        $this->assertSame($this->idOf($cookie), $report['id']);
        $this->assertSame(['visits' => 1], $report['before']);
        $this->assertSame(['visits' => 2], $report['after']);
    }

    #[Test]
    public function a_session_that_cannot_be_opened_is_reported_as_failed(): void
    {
        $this->server(savePath: "{$this->sessions}/missing");

        $response = $this->request('GET', '/me', 'PHPSESSID=' . str_repeat('a', 32));

        $this->assertSame(500, $response->status);
        $this->assertSame(array_replace(self::NOT_OPENED, ['failed' => true]), $this->report());
    }

    #[Test]
    public function the_form_is_reported_for_the_next_request_and_then_for_this_one(): void
    {
        $this->server();
        $this->assertNotNull($this->server);
        $post = $this->server->request(
            'POST',
            '/register',
            ['Accept: text/html', 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['name' => 'Erick', 'email' => 'bad', 'password' => 'secret']),
        );
        $sent = $this->report();

        $this->assertSame(303, $post->status);
        $this->assertFalse($sent['failed']);
        $this->assertNull($sent['formNow']);
        $this->assertSame(['email'], array_keys($sent['formNext']['errors']));
        $this->assertSame(['name' => 'Erick', 'email' => 'bad'], $sent['formNext']['input']);
        $this->assertSame([], $sent['after']);

        $this->request('GET', '/register', $this->cookie($post));

        $shown = $this->report();
        $this->assertSame($sent['formNext'], $shown['formNow']);
        $this->assertNull($shown['formNext']);
        $this->assertSame([], $shown['before']);
        $this->assertSame([], $shown['after']);
    }

    /** @return array<string, array{bool, array<string, mixed>|null}> */
    public static function reporting(): array
    {
        return ['without listeners' => [false, null], 'with listeners' => [true, []]];
    }

    #[Test]
    #[DataProvider('reporting')]
    public function the_data_is_only_copied_for_a_report(bool $reporting, ?array $copy): void
    {
        // Without a cookie no PHP session is opened, so it can be done in process.
        $persistence = new Persistence(new PhpSessionPersistence(), 'PHPSESSID', false, '', 0, $reporting);

        $persistence->initializeSessionFromRequest(new ServerRequest('GET', '/'));

        $this->assertTrue($persistence->isUsed());
        $this->assertSame($copy, $persistence->initialData());
    }
}
