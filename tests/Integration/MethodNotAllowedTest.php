<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Response;

class MethodNotAllowedTest extends TestCase
{
    private function handle(string $method, string $path): ResponseInterface
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.prod.yml'));
        $route = $app->route();
        $route->get('/items', fn() => ['list' => true]);
        $route->post('/items', fn() => ['created' => true]);
        $route->post('/login', fn() => ['token' => 'x']);
        $route->get('/users/{id:number}', fn() => ['user' => true]);
        $route->get('/ping', fn() => ['pong' => true]);
        $route->head('/ping', fn() => Response::json([], 204));
        return $app->handle(new ServerRequest($method, $path));
    }

    public static function notAllowed(): array
    {
        return [
            'GET and POST path' => ['DELETE', '/items', 'GET, HEAD, POST, OPTIONS'],
            'POST only path, no HEAD' => ['GET', '/login', 'POST, OPTIONS'],
            'HEAD without GET' => ['HEAD', '/login', 'POST, OPTIONS'],
            'path with a parameter' => ['PUT', '/users/5', 'GET, HEAD, OPTIONS'],
            'explicit HEAD route, listed once' => ['POST', '/ping', 'GET, HEAD, OPTIONS'],
        ];
    }

    #[Test]
    #[DataProvider('notAllowed')]
    public function method_not_allowed_lists_every_method_of_the_path(string $method, string $path, string $allow): void
    {
        $response = $this->handle($method, $path);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame($allow, $response->getHeaderLine('Allow'));
        $this->assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Method Not Allowed","status":405}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function parameter_that_does_not_match_is_not_found(): void
    {
        $response = $this->handle('PUT', '/users/abc');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Allow'));
    }

    #[Test]
    public function head_is_answered_by_the_get_route(): void
    {
        $response = $this->handle('HEAD', '/items');

        $this->assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function explicit_head_route_wins_over_get(): void
    {
        $response = $this->handle('HEAD', '/ping');

        $this->assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function options_is_answered_with_the_allowed_methods(): void
    {
        $response = $this->handle('OPTIONS', '/items');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }
}
