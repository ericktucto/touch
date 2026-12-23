<?php

namespace Touch\Tests\Plugin\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Tests\Integration\BuiltInServer;

/** End to end: the error pages with a real request and a real response. */
class ErrorPagesServerTest extends TestCase
{
    private static BuiltInServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = BuiltInServer::start(__DIR__ . '/../Fixtures/ErrorPagesServer');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    public static function errors(): array
    {
        return [
            '404' => ['/nope', 404, 'Not Found'],
            '500' => ['/boom', 500, 'Internal Server Error'],
        ];
    }

    #[Test]
    #[DataProvider('errors')]
    public function a_browser_gets_html(string $path, int $status, string $title): void
    {
        $response = self::$server->request('GET', $path, ['Accept: text/html,*/*;q=0.8']);

        $this->assertSame($status, $response->status);
        $this->assertSame('text/html; charset=utf-8', $response->header('Content-Type'));
        $this->assertStringContainsString("<h1>{$status} {$title}</h1>", $response->body);
        $this->assertStringNotContainsString('SQLSTATE', $response->body);
    }

    #[Test]
    #[DataProvider('errors')]
    public function curl_gets_problem_json(string $path, int $status, string $title): void
    {
        $response = self::$server->request('GET', $path, ['Accept: */*']);

        $this->assertSame($status, $response->status);
        $this->assertSame('application/problem+json', $response->header('Content-Type'));
        $this->assertSame(
            "{\"type\":\"about:blank\",\"title\":\"{$title}\",\"status\":{$status}}",
            $response->body,
        );
    }
}
