<?php

namespace Touch\Tests\Plugin\Session;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;
use Touch\Tests\Plugin\Fixtures\Session\SessionDirectory;

/** End to end: FormMiddleware and PreviousForm, with a real session. */
class FormServerTest extends TestCase
{
    use SessionDirectory;

    /** Options of SessionProvider: CacheFormServerTest runs these tests with the sessions in a cache. */
    protected const array OPTIONS = [];

    private const string FIXTURE = __DIR__ . '/../Fixtures/SessionServer';

    private static BuiltInServer $server;
    private static string $sessions;

    public static function setUpBeforeClass(): void
    {
        self::$sessions = sys_get_temp_dir() . '/touch-forms-' . bin2hex(random_bytes(6));
        mkdir(self::$sessions, 0o700);
        putenv('TOUCH_SESSION_DIR=' . self::$sessions);
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) static::OPTIONS));
        try {
            self::$server = BuiltInServer::start(self::FIXTURE);
        } catch (RuntimeException $exception) {
            // PHPUnit does not call tearDownAfterClass() when this method fails.
            rmdir(self::$sessions);
            throw $exception;
        } finally {
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_OPTIONS');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        self::removeDirectory(self::$sessions);
    }

    /** @param array<string, string> $fields */
    private function register(string $accept, array $fields = []): BuiltInServerResponse
    {
        return self::$server->request(
            'POST',
            '/register',
            ["Accept: {$accept}", 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['name' => 'Erick', 'email' => 'bad', 'password' => 'secret', ...$fields]),
        );
    }

    private function cookie(BuiltInServerResponse $response): string
    {
        return 'Cookie: ' . explode(';', $response->header('Set-Cookie'))[0];
    }

    #[Test]
    public function the_form_gets_the_errors_and_values_once(): void
    {
        $post = $this->register('text/html');

        $this->assertSame(303, $post->status);
        $this->assertSame('/register', $post->header('Location'));
        $cookie = $this->cookie($post);

        $form = self::$server->request('GET', '/register', [$cookie])->json();
        $this->assertSame(['email'], array_keys($form['errors']));
        $this->assertNotEmpty($form['errors']['email']);
        $this->assertSame('Erick', $form['name']);
        $this->assertSame('bad', $form['email']);
        $this->assertNull($form['password']);
        $this->assertSame([], $form['flashes']);

        $again = self::$server->request('GET', '/register', [$cookie])->json();
        $this->assertSame(
            ['errors' => [], 'name' => null, 'email' => null, 'password' => null, 'flashes' => []],
            $again,
        );
    }

    #[Test]
    public function malformed_json_from_a_browser_answers_400_without_a_redirect(): void
    {
        $post = self::$server->request(
            'POST',
            '/register',
            ['Accept: text/html', 'Content-Type: application/json'],
            '{"email":',
        );

        $this->assertSame(400, $post->status, $post->body);
        $this->assertSame('', $post->header('Location'));
        $this->assertSame('The JSON body is malformed: Syntax error', $post->json()['detail']);
    }

    #[Test]
    public function the_form_and_the_flash_messages_last_the_same(): void
    {
        $cookie = $this->cookie($this->register('text/html', ['notice' => 'Check the form']));
        // It does not use the session, so it consumes neither.
        self::$server->request('GET', '/plain', [$cookie]);

        $form = self::$server->request('GET', '/register', [$cookie])->json();
        $this->assertSame('Erick', $form['name']);
        $this->assertSame(['notice' => 'Check the form'], $form['flashes']);

        $again = self::$server->request('GET', '/register', [$cookie])->json();
        $this->assertNull($again['name']);
        $this->assertSame([], $again['flashes']);
    }

    #[Test]
    public function a_request_that_uses_the_session_consumes_both_without_reading_them(): void
    {
        $cookie = $this->cookie($this->register('text/html', ['notice' => 'Check the form']));
        self::$server->request('GET', '/visits', [$cookie]);

        $form = self::$server->request('GET', '/register', [$cookie])->json();
        $this->assertSame([], $form['errors']);
        $this->assertSame([], $form['flashes']);
    }

    #[Test]
    #[Group('twig')]
    public function a_twig_page_shows_the_errors_and_the_values_escaped(): void
    {
        putenv('TOUCH_SESSION_DIR=' . self::$sessions);
        putenv('TOUCH_SESSION_TWIG=before');
        putenv('TOUCH_SESSION_OPTIONS=' . json_encode((object) static::OPTIONS));
        try {
            $server = BuiltInServer::start(self::FIXTURE);
        } finally {
            putenv('TOUCH_SESSION_DIR');
            putenv('TOUCH_SESSION_TWIG');
            putenv('TOUCH_SESSION_OPTIONS');
        }
        try {
            $post = $server->request(
                'POST',
                '/twig-register',
                ['Accept: text/html', 'Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['name' => '<b>Ana</b>', 'email' => 'bad', 'password' => 'secret']),
            );
            $this->assertSame(303, $post->status);
            $this->assertSame('/twig-register', $post->header('Location'));

            $page = $server->request('GET', '/twig-register', [$this->cookie($post)]);

            $this->assertSame(200, $page->status);
            $this->assertStringContainsString('<p class="error">Email is not a valid email address</p>', $page->body);
            $this->assertStringContainsString('value="&lt;b&gt;Ana&lt;/b&gt;"', $page->body);
            $this->assertStringContainsString('value="bad"', $page->body);
            $this->assertStringNotContainsString('<b>Ana</b>', $page->body);
            $this->assertStringNotContainsString('secret', $page->body);
        } finally {
            $server->stop();
        }
    }

    #[Test]
    public function a_json_client_gets_the_422(): void
    {
        $response = $this->register('application/json');

        $this->assertSame(422, $response->status);
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertArrayHasKey('email', $response->json()['errors']);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    public function a_form_that_does_not_fail_opens_no_session(): void
    {
        $response = self::$server->request('POST', '/quiet', ['Accept: text/html']);

        $this->assertSame(200, $response->status);
        $this->assertSame(PHP_SESSION_NONE, $response->json()['status']);
        $this->assertFalse($response->hasHeader('Set-Cookie'));
    }
}
