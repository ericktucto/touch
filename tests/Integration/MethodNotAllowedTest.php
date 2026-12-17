<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Response;
use Touch\Http\Router;
use Touch\Tests\Integration\Fixtures\Middlewares\CorsMiddleware;

class MethodNotAllowedTest extends TestCase
{
    private function app(): Application
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.prod.yml'));
        $route = $app->route();
        $route->get('/items', fn() => ['list' => true]);
        $route->post('/items', fn() => ['created' => true]);
        $route->post('/login', fn() => ['token' => 'x']);
        $route->get('/users/{id:number}', fn() => ['user' => true]);
        $route->get('/ping', fn() => ['pong' => true]);
        $route->head('/ping', fn() => Response::json([], 204));
        $route->map(['GET', 'POST'], '/multi', fn() => ['multi' => true]);
        $route->get('/custom', fn() => ['custom' => true]);
        $route->options('/custom', fn() => Response::json([], 204)->withHeader('X-Custom', 'yes'));
        return $app;
    }

    private function handle(string $method, string $path): ResponseInterface
    {
        return $this->app()->handle(new ServerRequest($method, $path));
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

    #[Test]
    public function options_on_a_route_with_several_methods_lists_all_of_them(): void
    {
        $response = $this->handle('OPTIONS', '/multi');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }

    #[Test]
    public function route_with_several_methods_answers_each_of_them_and_no_other(): void
    {
        $this->assertSame(200, $this->handle('GET', '/multi')->getStatusCode());
        $this->assertSame(200, $this->handle('POST', '/multi')->getStatusCode());

        $response = $this->handle('DELETE', '/multi');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Allow'));
    }

    #[Test]
    public function own_options_route_wins_over_the_automatic_one(): void
    {
        $response = $this->handle('OPTIONS', '/custom');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('yes', $response->getHeaderLine('X-Custom'));
        $this->assertFalse($response->hasHeader('Allow'));
    }

    /** @return array<string, array{\Closure(Router): mixed, string, string, ?string}> */
    public static function pathsOfSeveralRoutes(): array
    {
        $own = '{"own":1}';
        $all = 'GET, HEAD, POST, OPTIONS';
        return [
            'GET in a host, POST in any' => [
                fn(Router $r) => [
                    $r->get('/who', fn() => ['a' => 1])->setHost('a.test'),
                    $r->post('/who', fn() => ['b' => 1]),
                ],
                'http://a.test/who',
                $all,
                null,
            ],
            'own OPTIONS before GET' => [
                fn(Router $r) => [$r->options('/x', fn() => ['own' => 1]), $r->get('/x', fn() => ['a' => 1])],
                '/x',
                '',
                $own,
            ],
            'own OPTIONS after GET' => [
                fn(Router $r) => [$r->get('/x', fn() => ['a' => 1]), $r->options('/x', fn() => ['own' => 1])],
                '/x',
                '',
                $own,
            ],
            'map with OPTIONS' => [
                fn(Router $r) => [$r->map(['GET', 'OPTIONS'], '/x', fn() => ['own' => 1])],
                '/x',
                '',
                $own,
            ],
            'parameters with another name' => [
                fn(Router $r) => [$r->get('/u/{id}', fn() => ['a' => 1]), $r->post('/u/{user}', fn() => ['b' => 1])],
                '/u/5',
                $all,
                null,
            ],
            'typed parameters with another name' => [
                fn(Router $r) => [
                    $r->get('/u/{id:number}', fn() => ['a' => 1]),
                    $r->post('/u/{user:number}', fn() => ['b' => 1]),
                ],
                '/u/5',
                $all,
                null,
            ],
            'parameters of another type' => [
                fn(Router $r) => [
                    $r->get('/u/{id:number}', fn() => ['a' => 1]),
                    $r->post('/u/{slug:slug}', fn() => ['b' => 1]),
                ],
                '/u/5',
                $all,
                null,
            ],
            'optional segment' => [
                fn(Router $r) => [$r->get('/d[/{p}]', fn() => ['a' => 1]), $r->post('/d', fn() => ['b' => 1])],
                '/d',
                $all,
                null,
            ],
            'fixed GET and variable POST' => [
                fn(Router $r) => [
                    $r->get('/users/me', fn() => ['a' => 1]),
                    $r->post('/users/{id}', fn() => ['b' => 1]),
                ],
                '/users/me',
                $all,
                null,
            ],
            'variable POST before fixed GET' => [
                fn(Router $r) => [
                    $r->post('/users/{id}', fn() => ['b' => 1]),
                    $r->get('/users/me', fn() => ['a' => 1]),
                ],
                '/users/me',
                $all,
                null,
            ],
        ];
    }

    /** @param \Closure(Router): mixed $routes */
    #[Test]
    #[DataProvider('pathsOfSeveralRoutes')]
    public function routes_that_share_a_path_do_not_break_get_or_options(
        \Closure $routes,
        string $url,
        string $allow,
        ?string $ownBody,
    ): void {
        $this->assertSame(200, $this->send($routes, 'GET', $url)->getStatusCode());

        $response = $this->send($routes, 'OPTIONS', $url);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($allow, $response->getHeaderLine('Allow'));
        if ($ownBody !== null) {
            $this->assertSame($ownBody, (string) $response->getBody());
        }
    }

    /** @param \Closure(Router): mixed $routes */
    private function send(\Closure $routes, string $method, string $url): ResponseInterface
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.prod.yml'));
        $routes($app->route());
        return $app->handle(new ServerRequest($method, $url));
    }

    public static function corsMiddleware(): array
    {
        return [
            'instance' => [new CorsMiddleware()],
            'class name' => [CorsMiddleware::class],
        ];
    }

    #[Test]
    #[DataProvider('corsMiddleware')]
    public function global_middleware_sees_the_automatic_options_response(CorsMiddleware|string $middleware): void
    {
        $app = $this->app();
        $app->route()->middleware($middleware);

        $response = $app->handle(new ServerRequest('OPTIONS', '/items'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function options_on_a_path_that_does_not_exist_is_not_found(): void
    {
        $response = $this->handle('OPTIONS', '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Allow'));
    }

    #[Test]
    public function options_between_other_requests_of_the_same_application(): void
    {
        $app = $this->app();

        $first = $app->handle(new ServerRequest('OPTIONS', '/items'));
        $get = $app->handle(new ServerRequest('GET', '/items'));
        $second = $app->handle(new ServerRequest('OPTIONS', '/items'));

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $second->getHeaderLine('Allow'));
    }

    #[Test]
    public function options_lists_the_same_methods_as_the_405_of_a_path_several_routes_meet(): void
    {
        $routes = fn(Router $r) => [
            $r->get('/users/me', fn() => ['a' => 1]),
            $r->post('/users/{id}', fn() => ['b' => 1]),
            $r->get('/users/{id}', fn() => ['c' => 1]), // GET is listed once
        ];

        $notAllowed = $this->send($routes, 'DELETE', '/users/me');
        $options = $this->send($routes, 'OPTIONS', '/users/me');

        $this->assertSame(405, $notAllowed->getStatusCode());
        $this->assertSame('GET, HEAD, POST, OPTIONS', $notAllowed->getHeaderLine('Allow'));
        $this->assertSame($notAllowed->getHeaderLine('Allow'), $options->getHeaderLine('Allow'));
    }
}
