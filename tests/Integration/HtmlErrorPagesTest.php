<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception as HttpException;
use League\Route\Http\Exception\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\Request;
use Touch\Http\ValidationException;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Touch\Tests\Integration\Fixtures\ErrorPages;

class HtmlErrorPagesTest extends TestCase
{
    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    private const string NOT_FOUND = '{"type":"about:blank","title":"Not Found","status":404}';

    private ArrayLogger $logger;

    private function app(?HtmlErrorRenderer $pages, string $config = 'config.prod.yml'): Application
    {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel("./tests/Integration/Fixtures/{$config}");
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger]);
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
        $app->route()->get('/invalid', function (): never {
            throw new ValidationException(['name' => ['Name is required']]);
        });
        $app->route()->get('/teapot', function (): never {
            throw new HttpException(418, 'short', null, ['Content-Type' => 'application/json', 'Vary' => 'Origin']);
        });
        return $app;
    }

    private function get(Application $app, string $path, ?string $accept = self::BROWSER): ResponseInterface
    {
        $headers = $accept === null ? [] : ['Accept' => $accept];
        return $app->handle(new ServerRequest('GET', $path, $headers));
    }

    #[Test]
    public function a_browser_gets_the_404_as_a_page(): void
    {
        $pages = new ErrorPages();
        $response = $this->get($this->app($pages), '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getReasonPhrase());
        $this->assertSame('<h1>404</h1>', (string) $response->getBody());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $problem = ['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404];
        $this->assertSame($problem, $pages->calls[0]['problem']);
    }

    #[Test]
    public function a_browser_gets_the_400_of_malformed_json_as_a_page(): void
    {
        $pages = new ErrorPages();
        $app = $this->app($pages);
        $app->route()->post('/data', fn(Request $request) => $request->body());

        $response = $app->handle(new Request(
            'POST',
            '/data',
            ['Accept' => self::BROWSER, 'Content-Type' => 'application/json'],
            '{"a":',
        ));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('<h1>400</h1>', (string) $response->getBody());
        $this->assertCount(1, $pages->calls);
        $this->assertSame(400, $pages->calls[0]['response']->getStatusCode());
        $this->assertSame('The JSON body is malformed: Syntax error', $pages->calls[0]['problem']['detail']);
        $this->assertSame([], $this->logger->records);
    }

    public static function jsonClients(): array
    {
        return ['any' => ['*/*'], 'without Accept' => [null], 'json' => ['application/json']];
    }

    #[Test]
    #[DataProvider('jsonClients')]
    public function other_clients_still_get_problem_json(?string $accept): void
    {
        $pages = new ErrorPages();
        $response = $this->get($this->app($pages), '/nope', $accept);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $this->assertSame([], $pages->calls);
    }

    #[Test]
    public function the_405_keeps_allow(): void
    {
        $response = $this->app(new ErrorPages())->handle(
            new ServerRequest('POST', '/boom', ['Accept' => self::BROWSER]),
        );

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('<h1>405</h1>', (string) $response->getBody());
        $this->assertSame('GET, HEAD, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function headers_of_the_http_exception_keep_their_vary_but_not_their_content_type(): void
    {
        $response = $this->get($this->app(new ErrorPages(contentType: null)), '/teapot');

        $this->assertSame(['Origin', 'Accept'], $response->getHeader('Vary'));
        $this->assertSame(['text/html; charset=utf-8'], $response->getHeader('Content-Type'));
    }

    #[Test]
    public function a_page_without_content_type_gets_the_html_one(): void
    {
        $response = $this->get($this->app(new ErrorPages(contentType: null)), '/bad');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function a_content_type_of_the_renderer_is_kept(): void
    {
        $response = $this->get($this->app(new ErrorPages(contentType: 'application/xhtml+xml')), '/bad');

        $this->assertSame('application/xhtml+xml', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function the_500_has_no_exception_member_without_debug_and_is_logged(): void
    {
        $pages = new ErrorPages();
        $response = $this->get($this->app($pages), '/boom');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['type', 'title', 'status'], array_keys($pages->calls[0]['problem']));
        $this->assertInstanceOf(RuntimeException::class, $pages->calls[0]['exception']);
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('Uncaught RuntimeException: SQLSTATE secret', $this->logger->records[0]['message']);
    }

    #[Test]
    public function the_500_has_the_exception_member_with_debug(): void
    {
        $pages = new ErrorPages();
        $this->get($this->app($pages, 'config.debug.yml'), '/boom');

        $this->assertSame('SQLSTATE secret', $pages->calls[0]['problem']['exception']['message']);
    }

    #[Test]
    public function the_422_gives_the_errors_as_an_array(): void
    {
        $pages = new ErrorPages();
        $response = $this->get($this->app($pages), '/invalid');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['name' => ['Name is required']], $pages->calls[0]['problem']['errors']);
    }

    #[Test]
    public function a_rejected_request_of_a_browser_is_a_page(): void
    {
        $backup = $_SERVER;
        $_SERVER = [...$_SERVER, 'REQUEST_URI' => '/boom', 'HTTP_ACCEPT' => self::BROWSER, 'HTTP_X_BAD' => "a\x01b"];
        try {
            $app = $this->app(new ErrorPages());
            $response = $app->handle($app->getContainer()->get(ServerRequestInterface::class));
        } finally {
            $_SERVER = $backup;
        }

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('<h1>400</h1>', (string) $response->getBody());
    }

    #[Test]
    public function a_rejected_accept_header_gets_problem_json(): void
    {
        $backup = $_SERVER;
        $_SERVER = [...$_SERVER, 'REQUEST_URI' => '/boom', 'HTTP_ACCEPT' => "text/html\x01"];
        try {
            $app = $this->app(new ErrorPages());
            $response = $app->handle($app->getContainer()->get(ServerRequestInterface::class));
        } finally {
            $_SERVER = $backup;
        }

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function an_exception_of_a_wrapper_is_a_page(): void
    {
        $app = $this->app(new ErrorPages());
        $app->route()->wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                throw new RuntimeException('wrapper down');
            }
        });

        $response = $this->get($app, '/bad');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('<h1>500</h1>', (string) $response->getBody());
    }

    public static function failingPages(): array
    {
        return [
            '404' => ['/nope', 404, 'Not Found', 1],
            '422' => ['/invalid', 422, 'Unprocessable Entity', 1],
            '500' => ['/boom', 500, 'Internal Server Error', 2],
        ];
    }

    #[Test]
    #[DataProvider('failingPages')]
    public function a_renderer_that_fails_answers_clean_problem_json(
        string $path,
        int $status,
        string $phrase,
        int $records,
    ): void {
        $response = $this->get($this->app(new ErrorPages(fails: true)), $path);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($phrase, $response->getReasonPhrase());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        $body = (string) $response->getBody();
        $this->assertStringStartsWith('{', $body);
        $this->assertJsonValueEquals($body, '$.status', $status);
        $this->assertStringNotContainsString('<h1>', $body);
        $this->assertCount($records, $this->logger->records);
        $last = $this->logger->records[$records - 1];
        $this->assertSame(LogLevel::ERROR, $last['level']);
        $this->assertSame('HTML error page failed: RuntimeException: template broken', $last['message']);
        $this->assertSame('template broken', $last['context']['exception']->getMessage());
    }

    #[Test]
    public function a_broken_logger_does_not_change_the_answer_of_a_failed_page(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([
            LoggerInterface::class => new ArrayLogger(true),
            HtmlErrorRenderer::class => new ErrorPages(fails: true),
        ]);

        $response = $this->get(Application::create($kernel), '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
    }

    #[Test]
    public function without_a_renderer_nothing_changes(): void
    {
        $response = $this->get($this->app(null), '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertFalse($response->hasHeader('Vary'));
    }
}
