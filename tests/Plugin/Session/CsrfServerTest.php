<?php

namespace Touch\Tests\Plugin\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;
use Touch\Tests\Plugin\Fixtures\Session\SessionDirectory;

/** End to end: CsrfMiddleware and the token, with a real session. */
class CsrfServerTest extends TestCase
{
    use SessionDirectory;

    /** Options of SessionProvider: CacheCsrfServerTest runs these tests with the sessions in a cache. */
    protected const array OPTIONS = [];

    private const string FIXTURE = __DIR__ . '/../Fixtures/SessionServer';

    private static BuiltInServer $server;
    private static string $sessions;

    public static function setUpBeforeClass(): void
    {
        self::$sessions = sys_get_temp_dir() . '/touch-csrf-' . bin2hex(random_bytes(6));
        mkdir(self::$sessions, 0o700);
        self::$server = self::start('');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        self::removeDirectory(self::$sessions);
    }

    /** @param array<string, mixed> $options Options of SessionProvider. */
    private static function start(string $twig, array $options = []): BuiltInServer
    {
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) [...static::OPTIONS, ...$options]));
        putenv('TOUCH_SESSION_DIR=' . self::$sessions);
        putenv("TOUCH_SESSION_TWIG={$twig}");
        try {
            return BuiltInServer::start(self::FIXTURE);
        } finally {
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_OPTIONS');
            putenv('TOUCH_SESSION_TWIG');
        }
    }

    /**
     * A page with a form, as a new visitor gets it.
     *
     * @return array{string, string} the cookie and the token
     */
    private function form(?BuiltInServer $server = null): array
    {
        $response = ($server ?? self::$server)->request('GET', '/form');

        return [$this->cookie($response), $this->token($response)];
    }

    private function cookie(BuiltInServerResponse $response): string
    {
        return explode(';', $response->header('Set-Cookie'))[0];
    }

    private function token(BuiltInServerResponse $response): string
    {
        $this->assertSame(1, preg_match('/name="_token" value="([0-9a-f]{64})"/', $response->body, $match));

        return $match[1];
    }

    private function send(
        string $method,
        string $cookie,
        string $field = '',
        string $header = '',
        string $path = '/protected',
        ?BuiltInServer $server = null,
    ): BuiltInServerResponse {
        $headers = ["Cookie: {$cookie}", 'Content-Type: application/x-www-form-urlencoded'];
        if ($header !== '') {
            $headers[] = "X-CSRF-Token: {$header}";
        }
        return ($server ?? self::$server)->request($method, $path, $headers, $field === '' ? '' : "_token={$field}");
    }

    /** @return array<string, array{string}> */
    public static function unsafeMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    #[Test]
    #[DataProvider('unsafeMethods')]
    public function an_unsafe_method_needs_the_token(string $method): void
    {
        [$cookie, $token] = $this->form();

        $this->assertSame(200, $this->send($method, $cookie, field: $token)->status);
        $this->assertSame(200, $this->send($method, $cookie, header: $token)->status);
        $this->assertSame(403, $this->send($method, $cookie)->status);
        $this->assertSame(403, $this->send($method, $cookie, field: str_repeat('a', 64))->status);
        $this->assertSame(403, $this->send($method, $cookie, header: 'bad')->status);
    }

    #[Test]
    public function the_403_is_problem_json(): void
    {
        $response = $this->send('POST', '');

        $this->assertSame(403, $response->status);
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertSame('The CSRF token is missing or invalid', $response->json()['detail']);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    public function the_token_of_another_session_is_rejected(): void
    {
        [$cookie] = $this->form();
        [, $other] = $this->form();

        $this->assertSame(403, $this->send('POST', $cookie, field: $other)->status);
        $this->assertSame(403, $this->send('POST', '', field: $other)->status);
    }

    #[Test]
    public function a_get_needs_no_token(): void
    {
        $this->assertSame(200, self::$server->request('GET', '/protected')->status);
    }

    #[Test]
    public function two_forms_share_the_token_and_it_is_not_consumed(): void
    {
        [$cookie, $token] = $this->form();

        $second = $this->token(self::$server->request('GET', '/form', ["Cookie: {$cookie}"]));

        $this->assertSame($token, $second);
        $this->assertSame(200, $this->send('POST', $cookie, field: $token)->status);
        $this->assertSame(200, $this->send('POST', $cookie, field: $token)->status);
    }

    /**
     * PHP's sessions keep the one of a login that saves nothing; the cache does not.
     *
     * @return array<string, array{array<string, mixed>, string}> the options and the path of the login
     */
    public static function lockingModes(): array
    {
        return [
            'locking' => [[], '/protected-login'],
            'non_locking' => [['persistence' => ['ext' => ['non_locking' => true]]], '/protected-login'],
        ];
    }

    #[Test]
    #[DataProvider('lockingModes')]
    public function a_login_changes_the_token(array $options, string $path): void
    {
        $server = self::start('', $options);
        try {
            [$cookie, $old] = $this->form($server);

            $login = $this->send('POST', $cookie, field: $old, path: $path, server: $server);

            $this->assertSame(200, $login->status);
            $logged = $this->cookie($login);
            $this->assertSame(403, $this->send('POST', $logged, field: $old, server: $server)->status);
            $new = $this->token($server->request('GET', '/form', ["Cookie: {$logged}"]));
            $this->assertNotSame($old, $new);
            $this->assertSame(200, $this->send('POST', $logged, field: $new, server: $server)->status);
        } finally {
            $server->stop();
        }
    }

    #[Test]
    public function a_page_drawn_by_the_login_request_has_the_new_token(): void
    {
        [$cookie, $old] = $this->form();

        $login = $this->send('POST', $cookie, field: $old, path: '/login-page');

        $logged = $this->cookie($login);
        $new = $this->token($login);
        $this->assertNotSame($old, $new);
        $this->assertSame(403, $this->send('POST', $logged, field: $old)->status);
        $this->assertSame(200, $this->send('POST', $logged, field: $new)->status);
    }

    /** @return array<string, array{string}> */
    public static function providerOrders(): array
    {
        return ['Twig first' => ['before'], 'sessions first' => ['after']];
    }

    #[Test]
    #[DataProvider('providerOrders')]
    #[Group('twig')]
    public function the_twig_functions_give_the_token(string $order): void
    {
        $server = self::start($order);
        try {
            $page = $server->request('GET', '/twig-form');
            $token = $this->token($page);
            $this->assertStringContainsString("content=\"{$token}\"", $page->body);
            $this->assertStringContainsString('<input type="hidden"', $page->body);

            $response = $server->request('POST', '/protected', [
                'Cookie: ' . $this->cookie($page),
                "X-CSRF-Token: {$token}",
            ]);
            $this->assertSame(200, $response->status);
        } finally {
            $server->stop();
        }
    }
}
