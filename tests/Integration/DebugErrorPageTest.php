<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\DebugErrorPage;
use Touch\Http\HtmlErrorRenderer;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Touch\Tests\Integration\Fixtures\DebugPage;
use Touch\Tests\Integration\Fixtures\ErrorPages;

class DebugErrorPageTest extends TestCase
{
    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    private ArrayLogger $logger;

    private function app(
        DebugErrorPage $debugPage,
        ?HtmlErrorRenderer $pages = null,
        string $config = 'config.debug.yml',
    ): Application {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel("./tests/Integration/Fixtures/{$config}");
        $kernel->getBuilder()->addDefinitions([
            LoggerInterface::class => $this->logger,
            DebugErrorPage::class => $debugPage,
        ]);
        if ($pages !== null) {
            $kernel->getBuilder()->addDefinitions([HtmlErrorRenderer::class => $pages]);
        }
        $app = Application::create($kernel);
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });
        $app->route()->get('/bad', function (): never {
            throw new BadRequestException('Invalid id');
        });
        return $app;
    }

    private function get(Application $app, string $path, string $accept = self::BROWSER): ResponseInterface
    {
        return $app->handle(new ServerRequest('GET', $path, ['Accept' => $accept]));
    }

    public static function renderers(): array
    {
        return ['without renderer' => [false], 'with renderer' => [true]];
    }

    #[Test]
    #[DataProvider('renderers')]
    public function a_browser_gets_the_500_drawn_for_the_developer(bool $withRenderer): void
    {
        $debugPage = new DebugPage();
        $pages = new ErrorPages();

        $response = $this->get($this->app($debugPage, $withRenderer ? $pages : null), '/boom');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('<h1>trace</h1>', (string) $response->getBody());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame(['Accept'], $response->getHeader('Vary'));
        $this->assertSame('SQLSTATE secret', $debugPage->calls[0]['exception']->getMessage());
        $this->assertFalse($debugPage->calls[0]['response']->hasHeader('Content-Type'));
        $this->assertSame([], $pages->calls);
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('Uncaught RuntimeException: SQLSTATE secret', $this->logger->records[0]['message']);
    }

    #[Test]
    public function a_content_type_of_the_page_is_kept(): void
    {
        $response = $this->get($this->app(new DebugPage('application/xhtml+xml')), '/boom');

        $this->assertSame('application/xhtml+xml', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function it_is_not_used_without_debug(): void
    {
        $debugPage = new DebugPage();

        $response = $this->get($this->app($debugPage, config: 'config.prod.yml'), '/boom');

        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertFalse($response->hasHeader('Vary'));
        $this->assertSame([], $debugPage->calls);
    }

    #[Test]
    #[DataProvider('renderers')]
    public function a_json_client_still_gets_problem_json(bool $withRenderer): void
    {
        $debugPage = new DebugPage();
        $pages = $withRenderer ? new ErrorPages() : null;

        $response = $this->get($this->app($debugPage, $pages), '/boom', '*/*');

        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $this->assertJsonValueEquals((string) $response->getBody(), '$.exception.message', 'SQLSTATE secret');
        $this->assertSame([], $debugPage->calls);
    }

    #[Test]
    public function it_is_not_used_on_a_4xx(): void
    {
        $debugPage = new DebugPage();
        $pages = new ErrorPages();
        $app = $this->app($debugPage, $pages);

        $this->assertSame('<h1>400</h1>', (string) $this->get($app, '/bad')->getBody());
        $this->assertSame('<h1>404</h1>', (string) $this->get($app, '/nope')->getBody());
        $this->assertSame([], $debugPage->calls);
    }

    #[Test]
    public function a_4xx_without_renderer_does_not_vary(): void
    {
        $response = $this->get($this->app(new DebugPage()), '/bad');

        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    #[Test]
    #[DataProvider('renderers')]
    public function one_that_fails_is_logged_and_the_error_answered_as_without_it(bool $withRenderer): void
    {
        $pages = $withRenderer ? new ErrorPages() : null;

        $response = $this->get($this->app(new DebugPage(fails: true), $pages), '/boom');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $body = (string) $response->getBody();
        if ($withRenderer) {
            $this->assertSame('<h1>500</h1>', $body);
        } else {
            $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
            $this->assertStringStartsWith('{', $body);
            $this->assertJsonValueEquals($body, '$.status', 500);
        }
        $this->assertSame([
            'Uncaught RuntimeException: SQLSTATE secret',
            'Debug error page failed: RuntimeException: debug page broken',
        ], array_column($this->logger->records, 'message'));
    }

    #[Test]
    public function when_both_pages_fail_the_answer_is_clean_problem_json(): void
    {
        $app = $this->app(new DebugPage(fails: true), new ErrorPages(fails: true));

        $response = $this->get($app, '/boom');

        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('{', (string) $response->getBody());
        $this->assertCount(3, $this->logger->records);
    }
}
