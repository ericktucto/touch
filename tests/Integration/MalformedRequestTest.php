<?php

namespace Touch\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Touch\Application;
use Touch\Core\Factories\ServerRequest as ServerRequestFactory;
use Touch\Core\Kernel;
use Touch\Http\Request;
use Touch\Tests\Integration\Fixtures\ArrayLogger;

/**
 * Requests that PHP accepts and Guzzle does not. In the CLI the headers come from $_SERVER, as HTTP_*.
 */
class MalformedRequestTest extends TestCase
{
    private ArrayLogger $logger;
    private bool $routeRan = false;

    private function app(): Application
    {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger]);
        $app = Application::create($kernel);
        $app->route()->post('/items', function (): array {
            $this->routeRan = true;
            return ['ok' => true];
        });
        return $app;
    }

    /** @param array<string, string> $server */
    private function withServer(array $server, callable $run): mixed
    {
        $backup = $_SERVER;
        $_SERVER = [...$_SERVER, 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/items?a=1', ...$server];
        try {
            return $run();
        } finally {
            $_SERVER = $backup;
        }
    }

    /** @param array<string, string> $server */
    private function answer(array $server, ?MiddlewareInterface $wrapper = null): ResponseInterface
    {
        return $this->withServer($server, function () use ($wrapper): ResponseInterface {
            $app = $this->app();
            if ($wrapper !== null) {
                $app->route()->wrap($wrapper);
            }
            return $app->handle($app->getContainer()->get(ServerRequestInterface::class));
        });
    }

    public static function malformedHeaders(): array
    {
        return [
            'control character' => [['HTTP_X_A' => "a\x01b"]],
            'NUL byte' => [['HTTP_X_A' => "a\0b"]],
            'credential with a control character' => [['HTTP_AUTHORIZATION' => "Bearer secret\x01"]],
            'content type with a control character' => [['CONTENT_TYPE' => "application/json\x01"]],
            'folded header' => [['HTTP_X_A' => "a\r\n b"]],
            'name with a slash' => [['HTTP_A/B' => '1']],
        ];
    }

    #[Test]
    #[DataProvider('malformedHeaders')]
    public function a_malformed_header_is_a_400_and_no_route_runs(array $server): void
    {
        $response = $this->answer($server);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Bad Request","status":400,'
                . '"detail":"The request has a header or a URL that is not valid"}',
            (string) $response->getBody(),
        );
        $this->assertFalse($this->routeRan);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function the_same_request_without_the_malformed_header_runs_the_route(): void
    {
        $response = $this->answer(['HTTP_X_A' => 'ab']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->routeRan);
    }

    #[Test]
    public function wrappers_see_the_rejected_request_and_its_response(): void
    {
        $wrapper = new class implements MiddlewareInterface {
            /** @var list<string> */
            public array $log = [];

            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                $response = $next->handle($request);
                $this->log[] = "{$request->getMethod()} {$request->getUri()->getPath()} {$response->getStatusCode()}";
                return $response;
            }
        };

        $this->answer(['HTTP_X_A' => "a\x01b"], $wrapper);

        $this->assertSame(['POST /items 400'], $wrapper->log);
    }

    #[Test]
    public function the_rejection_does_not_carry_the_value_of_the_header(): void
    {
        $request = $this->withServer(
            ['HTTP_AUTHORIZATION' => "Bearer secret\x01"],
            fn(): Request => ServerRequestFactory::create(),
        );

        $this->assertSame([], $request->getHeader('Authorization'));
        $this->assertStringNotContainsString('secret', (string) $request->getAttribute(Request::REJECTION));
    }
}
