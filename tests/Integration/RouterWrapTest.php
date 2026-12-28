<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Request;

class RouterWrapTest extends TestCase
{
    private const GENERIC = '{"type":"about:blank","title":"Internal Server Error","status":500}';

    private function app(): Application
    {
        $app = Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
        $app->route()->get('/ok', fn() => ['ok' => true]);
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });
        return $app;
    }

    private function tag(string $name, ?\ArrayObject $log = null): MiddlewareInterface
    {
        return new class ($name, $log) implements MiddlewareInterface {
            public function __construct(private string $name, private ?\ArrayObject $log) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                $this->log?->append("in:{$this->name}");
                $response = $next->handle($request);
                $this->log?->append("out:{$this->name}");
                return $response->withAddedHeader('X-Wrap', $this->name);
            }
        };
    }

    public static function paths(): array
    {
        return [
            'found' => ['GET', '/ok', 200],
            'not found' => ['GET', '/nope', 404],
            'method not allowed' => ['POST', '/ok', 405],
            'throwing route' => ['GET', '/boom', 500],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function wrapper_sees_and_changes_every_response(string $method, string $path, int $status): void
    {
        $app = $this->app();
        $app->route()->wrap($this->tag('a'));

        $response = $app->handle(new ServerRequest($method, $path));

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('a', $response->getHeaderLine('X-Wrap'));
    }

    #[Test]
    public function wrappers_see_the_400_of_malformed_json(): void
    {
        $seen = new \ArrayObject();
        $spy = fn(string $name): MiddlewareInterface => new class ($name, $seen) implements MiddlewareInterface {
            public function __construct(private string $name, private \ArrayObject $seen) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                $response = $next->handle($request);
                $this->seen[$this->name] = $response->getStatusCode();
                return $response;
            }
        };
        $app = $this->app();
        $app->route()->post('/data', fn(Request $request) => $request->body());
        $app->route()->wrap($spy('normal'))->wrap($spy('outermost'), outermost: true);

        $response = $app->handle(new Request('POST', '/data', ['Content-Type' => 'application/json'], '{"a":'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['normal' => 400, 'outermost' => 400], $seen->getArrayCopy());
    }

    #[Test]
    public function throwing_route_keeps_generic_500_body(): void
    {
        $app = $this->app();
        $app->route()->wrap($this->tag('a'));

        $response = $app->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(self::GENERIC, (string) $response->getBody());
    }

    #[Test]
    public function wrappers_run_in_the_order_they_are_added(): void
    {
        $log = new \ArrayObject();
        $app = $this->app();
        $app->route()->wrap($this->tag('first', $log))->wrap($this->tag('second', $log));

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(['in:first', 'in:second', 'out:second', 'out:first'], $log->getArrayCopy());
        $this->assertSame(['second', 'first'], $response->getHeader('X-Wrap'));
    }

    #[Test]
    public function an_outermost_wrapper_runs_outside_the_ones_already_added(): void
    {
        $log = new \ArrayObject();
        $app = $this->app();
        $app->route()
            ->wrap($this->tag('a', $log))
            ->wrap($this->tag('b', $log))
            ->wrap($this->tag('c', $log), outermost: true)
            ->wrap($this->tag('d', $log));

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(
            ['in:c', 'in:a', 'in:b', 'in:d', 'out:d', 'out:b', 'out:a', 'out:c'],
            $log->getArrayCopy(),
        );
        $this->assertSame(['d', 'b', 'a', 'c'], $response->getHeader('X-Wrap'));
    }

    #[Test]
    public function the_last_outermost_wrapper_added_is_the_outer_one(): void
    {
        $log = new \ArrayObject();
        $app = $this->app();
        $app->route()
            ->wrap($this->tag('first', $log), outermost: true)
            ->wrap($this->tag('second', $log), outermost: true);

        $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(['in:second', 'in:first', 'out:first', 'out:second'], $log->getArrayCopy());
    }

    #[Test]
    public function an_outermost_wrapper_sees_the_500_of_a_wrapper_added_before_it(): void
    {
        $app = $this->app();
        $app->route()->wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                throw new RuntimeException('wrapper secret');
            }
        })->wrap($this->tag('outer'), outermost: true);

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(self::GENERIC, (string) $response->getBody());
        $this->assertSame('outer', $response->getHeaderLine('X-Wrap'));
    }

    #[Test]
    public function wrapper_that_throws_gets_generic_500(): void
    {
        $app = $this->app();
        $app->route()->wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                throw new RuntimeException('wrapper secret');
            }
        });

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(self::GENERIC, (string) $response->getBody());
        $this->assertStringNotContainsString('secret', $response->getReasonPhrase());
    }

    #[Test]
    public function outer_wrapper_sees_the_500_of_an_inner_wrapper_that_throws(): void
    {
        $app = $this->app();
        $app->route()->wrap($this->tag('outer'))->wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                throw new RuntimeException('wrapper secret');
            }
        });

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(self::GENERIC, (string) $response->getBody());
        $this->assertSame('outer', $response->getHeaderLine('X-Wrap'));
    }

    #[Test]
    public function wrapper_can_answer_without_calling_the_handler(): void
    {
        $app = $this->app();
        $app->route()->wrap(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                return new PsrResponse(418);
            }
        });

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(418, $response->getStatusCode());
    }
}
