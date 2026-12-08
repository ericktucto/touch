<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception as HttpException;
use League\Route\Http\Exception\BadRequestException;
use League\Route\Http\Exception\MethodNotAllowedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Tests\Integration\Fixtures\Middlewares\FailingConstructorMiddleware;

class ThrowableHandlerTest extends TestCase
{
    private const GENERIC = '{"type":"about:blank","title":"Internal Server Error","status":500}';

    private function request(string $fixture, string $path): ResponseInterface
    {
        $app = Application::create($this->quietKernel("./tests/Integration/Fixtures/{$fixture}"));
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });
        $app->route()->get('/bad', function (): never {
            throw new BadRequestException('Invalid id');
        });
        return $app->handle(new ServerRequest('GET', $path));
    }

    public static function noDebugFixtures(): array
    {
        return ['testing' => ['config.yml'], 'production' => ['config.prod.yml']];
    }

    public static function allFixtures(): array
    {
        return [...self::noDebugFixtures(), 'debug' => ['config.debug.yml']];
    }

    #[Test]
    #[DataProvider('noDebugFixtures')]
    public function generic_500_without_debug(string $fixture): void
    {
        $response = $this->request($fixture, '/boom');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getReasonPhrase());
        $this->assertSame(self::GENERIC, (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
        $this->assertStringNotContainsString('secret', (string) $response->getBody());
        $this->assertStringNotContainsString('secret', $response->getReasonPhrase());
    }

    #[Test]
    public function exception_details_with_debug(): void
    {
        $response = $this->request('config.debug.yml', '/boom');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getReasonPhrase());
        $body = (string) $response->getBody();
        $this->assertJsonValueEquals($body, '$.title', 'Internal Server Error');
        $this->assertJsonValueEquals($body, '$.status', 500);
        $this->assertJsonValueEquals($body, '$.type', 'about:blank');
        $this->assertJsonValueEquals($body, '$.exception.class', 'RuntimeException');
        $this->assertJsonValueEquals($body, '$.exception.message', 'SQLSTATE secret');
        $data = json_decode($body, true);
        $this->assertIsString($data['exception']['file']);
        $this->assertIsInt($data['exception']['line']);
        $this->assertIsArray($data['exception']['trace']);
        $this->assertStringNotContainsString('secret', $response->getReasonPhrase());
    }

    #[Test]
    #[DataProvider('allFixtures')]
    public function http_exceptions_keep_status_and_message_as_detail(string $fixture): void
    {
        $response = $this->request($fixture, '/bad');
        $this->assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertSame('Bad Request', $response->getReasonPhrase());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
        $this->assertJsonValueEquals($body, '$.detail', 'Invalid id');
        $this->assertJsonValueEquals($body, '$.title', 'Bad Request');
        $this->assertJsonValueEquals($body, '$.status', 400);
    }

    #[Test]
    #[DataProvider('allFixtures')]
    public function unknown_route_stays_404(string $fixture): void
    {
        $response = $this->request($fixture, '/nope');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('{"type":"about:blank","title":"Not Found","status":404}', (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
    }

    #[Test]
    public function http_exception_with_invalid_utf8_still_answers_json(): void
    {
        $app = Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
        $app->route()->get('/utf8', function (): never {
            throw new BadRequestException("bad \xB1 id");
        });

        $response = $app->handle(new ServerRequest('GET', '/utf8'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertJson((string) $response->getBody());
        $this->assertJsonValueEquals((string) $response->getBody(), '$.status', 400);
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
    }

    #[Test]
    public function http_exception_headers_are_kept(): void
    {
        $app = Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
        $app->route()->get('/allow', function (): never {
            throw new MethodNotAllowedException(['GET', 'POST']);
        });

        $response = $app->handle(new ServerRequest('GET', '/allow'));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, POST', $response->getHeaderLine('Allow'));
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
    }

    #[Test]
    public function no_detail_or_exception_in_500_without_debug(): void
    {
        $data = json_decode((string) $this->request('config.prod.yml', '/boom')->getBody(), true);
        $this->assertSame(['type', 'title', 'status'], array_keys($data));
    }

    #[Test]
    public function members_order_with_debug(): void
    {
        $data = json_decode((string) $this->request('config.debug.yml', '/bad')->getBody(), true);
        $this->assertSame(['type', 'title', 'status', 'detail'], array_keys($data));
        $data = json_decode((string) $this->request('config.debug.yml', '/boom')->getBody(), true);
        $this->assertSame(['type', 'title', 'status', 'exception'], array_keys($data));
    }

    #[Test]
    public function exception_content_type_header_does_not_win(): void
    {
        $app = Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
        $app->route()->get('/teapot', function (): never {
            throw new HttpException(418, 'short', null, ['Content-Type' => 'text/html', 'X-Extra' => 'yes']);
        });

        $response = $app->handle(new ServerRequest('GET', '/teapot'));

        $this->assertSame(418, $response->getStatusCode());
        $this->assertSame(['application/problem+json'], $response->getHeader('Content-Type'));
        $this->assertSame('yes', $response->getHeaderLine('X-Extra'));
    }

    public static function failingMiddleware(): array
    {
        $failing = FailingConstructorMiddleware::class;
        return [
            'router' => ['/ok', function (Application $app) use ($failing): void {
                $app->route()->get('/ok', fn() => []);
                $app->route()->middleware($failing);
            }],
            'group' => ['/g/ok', function (Application $app) use ($failing): void {
                $app->route()->group('/g', fn($group) => $group->get('/ok', fn() => []), $failing);
            }],
            'route' => ['/ok', function (Application $app) use ($failing): void {
                $app->route()->get('/ok', fn() => [])->lazyMiddleware($failing);
            }],
        ];
    }

    // league/route builds these before its throwable handler is on the stack; Touch\Http\Router::dispatch() covers it.
    #[Test]
    #[DataProvider('failingMiddleware')]
    public function middleware_that_fails_to_build_gets_generic_500(string $path, callable $register): void
    {
        $app = Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
        $register($app);

        $response = $app->handle(new ServerRequest('GET', $path));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getReasonPhrase());
        $this->assertSame(self::GENERIC, (string) $response->getBody());
    }
}
