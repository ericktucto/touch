<?php

namespace Touch\Tests\Plugin\Whoops;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;
use Touch\Tests\Integration\BuiltInServerResponse;

/** The Whoops plugin end to end: one server for each config, with and without the error pages of Twig. */
class WhoopsServerTest extends TestCase
{
    private const string BROWSER = 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    private const string FORM = 'Content-Type: application/x-www-form-urlencoded';

    /** @var array<string, BuiltInServer> */
    private static array $servers = [];

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            $server->stop();
        }
        self::$servers = [];
    }

    private static function server(string $config, bool $twig = false): BuiltInServer
    {
        $key = $config . ($twig ? '+twig' : '');
        if (!isset(self::$servers[$key])) {
            // The server inherits the environment of this process.
            $variables = [
                'TOUCH_CONFIG' => "{$config}.yml",
                'TOUCH_TWIG_PAGES' => $twig ? '1' : '0',
                'TOUCH_DB_PASSWORD' => 'env-secret-value',
                'TOUCH_VISIBLE' => 'env-visible-value',
            ];
            foreach ($variables as $name => $value) {
                putenv("{$name}={$value}");
            }
            try {
                self::$servers[$key] = BuiltInServer::start(
                    __DIR__ . '/../Fixtures/WhoopsServer',
                    [
                        // $_ENV filled, and the worst case for the arguments of the stack frames.
                        'variables_order=EGPCS',
                        'zend.exception_ignore_args=0',
                        // PHP errors to the log of the server, whatever the php.ini says.
                        'error_reporting=32767',
                        'log_errors=1',
                        'error_log=',
                    ],
                );
            } finally {
                foreach (array_keys($variables) as $name) {
                    putenv($name);
                }
            }
        }
        return self::$servers[$key];
    }

    private function assertWhoopsPage(BuiltInServerResponse $response): void
    {
        $this->assertSame(500, $response->status);
        $this->assertStringStartsWith('text/html', $response->header('Content-Type'));
        $this->assertSame('Accept', $response->header('Vary'));
        $this->assertStringContainsString('Whoops! There was an error.', $response->body);
        $this->assertStringContainsString('frame-code-container', $response->body);
    }

    public static function debugServers(): array
    {
        return ['without Twig' => ['testing-debug', false], 'with the pages of Twig' => ['error-pages-debug', true]];
    }

    #[Test]
    #[DataProvider('debugServers')]
    public function a_browser_gets_the_whoops_page_on_a_500(string $config, bool $twig): void
    {
        $response = self::server($config, $twig)->request('GET', '/boom', [self::BROWSER]);

        $this->assertWhoopsPage($response);
        $this->assertStringContainsString('SQLSTATE broken', $response->body);
        $this->assertStringNotContainsString('<p>user error</p>', $response->body);
    }

    #[Test]
    #[DataProvider('debugServers')]
    public function curl_gets_problem_json_with_the_exception(string $config, bool $twig): void
    {
        $response = self::server($config, $twig)->request('GET', '/boom', ['Accept: */*']);

        $this->assertSame(500, $response->status);
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertSame('SQLSTATE broken', $response->json()['exception']['message']);
    }

    #[Test]
    public function a_404_is_still_the_page_of_twig(): void
    {
        $response = self::server('error-pages-debug', true)->request('GET', '/nope', [self::BROWSER]);

        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('<p>user 404</p>', $response->body);
        $this->assertStringNotContainsString('Whoops!', $response->body);
    }

    #[Test]
    public function without_debug_the_500_is_problem_json(): void
    {
        $response = self::server('production')->request('GET', '/boom', [self::BROWSER]);

        $this->assertSame(500, $response->status);
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertFalse($response->hasHeader('Vary'));
        $this->assertSame('{"type":"about:blank","title":"Internal Server Error","status":500}', $response->body);
    }

    #[Test]
    public function without_debug_the_500_is_the_page_of_twig(): void
    {
        $response = self::server('error-pages', true)->request('GET', '/boom', [self::BROWSER]);

        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('<p>user error</p>', $response->body);
        $this->assertStringNotContainsString('SQLSTATE', $response->body);
    }

    #[Test]
    public function the_passwords_are_not_on_the_page(): void
    {
        $response = self::server('testing-debug')->request(
            'POST',
            '/boom?password=query-secret&page=query-visible',
            [self::BROWSER, self::FORM, 'Cookie: password=cookie-secret'],
            'password=post-secret&user[name]=nested-name&user[Passphrase]=nested-secret&visible=post-visible',
        );

        $this->assertWhoopsPage($response);
        foreach (['env-secret', 'post-secret', 'nested-secret', 'query-secret', 'cookie-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->body);
        }
        // The tables are there, and an array with a password is hidden as a whole.
        $this->assertStringContainsString('env-visible-value', $response->body);
        $this->assertStringContainsString('post-visible', $response->body);
        $this->assertStringNotContainsString('nested-name', $response->body);
    }

    #[Test]
    public function a_basic_authorization_is_not_on_the_page(): void
    {
        $credentials = base64_encode('erick:basic-secret');

        $response = self::server('testing-debug')->request(
            'GET',
            '/boom',
            [self::BROWSER, "Authorization: bAsIc {$credentials}"],
        );

        $this->assertWhoopsPage($response);
        $this->assertStringContainsString('HTTP_AUTHORIZATION', $response->body);
        $this->assertStringNotContainsString($credentials, $response->body);
    }

    #[Test]
    public function a_bearer_token_is_shown(): void
    {
        $response = self::server('testing-debug')->request(
            'GET',
            '/boom',
            [self::BROWSER, 'Authorization: Bearer visible-token'],
        );

        $this->assertStringContainsString('Bearer visible-token', $response->body);
    }

    #[Test]
    public function a_deprecation_in_a_route_is_logged_and_not_a_500_with_debug(): void
    {
        $server = self::server('testing-debug');

        $response = $server->request('GET', '/deprecation', [self::BROWSER]);

        $this->assertSame(200, $response->status);
        $this->assertSame('{"ok":true}', $response->body);
        $this->assertStringContainsString('old API in use', $server->log());
    }

    #[Test]
    public function a_warning_in_a_route_is_a_500_with_debug(): void
    {
        $response = self::server('testing-debug')->request('GET', '/warning', [self::BROWSER]);

        $this->assertWhoopsPage($response);
        $this->assertStringContainsString('Undefined array key', $response->body);
    }

    #[Test]
    public function a_warning_in_a_route_does_not_stop_it_without_debug(): void
    {
        $response = self::server('production')->request('GET', '/warning');

        $this->assertSame(200, $response->status);
        $this->assertSame('{"value":null}', $response->body);
    }
}
