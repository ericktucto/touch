<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Route;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Response;

/**
 * Routes with the same method and path that only differ in scheme, host or port: the request is answered by the one it
 * meets. Every request gets its own application, because the routes are frozen after the first request.
 */
class RouteConditionsTest extends TestCase
{
    private function newApp(): Application
    {
        return Application::create($this->quietKernel('./tests/Integration/Fixtures/config.prod.yml'));
    }

    /** @param array{scheme?: string, host?: string, port?: int} $conditions */
    private function where(Route $route, array $conditions): Route
    {
        if (isset($conditions['scheme'])) {
            $route->setScheme($conditions['scheme']);
        }
        if (isset($conditions['host'])) {
            $route->setHost($conditions['host']);
        }
        if (isset($conditions['port'])) {
            $route->setPort($conditions['port']);
        }
        return $route;
    }

    private function send(Application $app, string $method, string $url): ResponseInterface
    {
        return $app->handle(new ServerRequest($method, $url));
    }

    /** @return array<string, array{array<string, mixed>, string, array<string, mixed>, string}> */
    public static function conditions(): array
    {
        return [
            'hosts' => [
                ['host' => 'a.example.com'],
                'http://a.example.com/who',
                ['host' => 'b.example.com'],
                'http://b.example.com/who',
            ],
            'schemes' => [
                ['scheme' => 'http'],
                'http://example.com/who',
                ['scheme' => 'https'],
                'https://example.com/who',
            ],
            'ports' => [
                ['port' => 8080],
                'http://example.com:8080/who',
                ['port' => 9090],
                'http://example.com:9090/who',
            ],
        ];
    }

    /**
     * @param array{scheme?: string, host?: string, port?: int} $a
     * @param array{scheme?: string, host?: string, port?: int} $b
     */
    private function twoRoutes(array $a, array $b): Application
    {
        $app = $this->newApp();
        $this->where($app->route()->get('/who', fn() => ['where' => 'a']), $a);
        $this->where($app->route()->get('/who', fn() => ['where' => 'b']), $b);
        return $app;
    }

    /**
     * @param array{scheme?: string, host?: string, port?: int} $a
     * @param array{scheme?: string, host?: string, port?: int} $b
     */
    #[Test]
    #[DataProvider('conditions')]
    public function same_method_and_path_each_condition_answers_with_its_own_route(
        array $a,
        string $urlA,
        array $b,
        string $urlB,
    ): void {
        $responseA = $this->send($this->twoRoutes($a, $b), 'GET', $urlA);
        $responseB = $this->send($this->twoRoutes($a, $b), 'GET', $urlB);

        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertSame('{"where":"a"}', (string) $responseA->getBody());
        $this->assertSame(200, $responseB->getStatusCode());
        $this->assertSame('{"where":"b"}', (string) $responseB->getBody());
    }

    /**
     * @param array{scheme?: string, host?: string, port?: int} $a
     * @param array{scheme?: string, host?: string, port?: int} $b
     */
    #[Test]
    #[DataProvider('conditions')]
    public function same_method_and_path_options_is_answered_on_each_condition(
        array $a,
        string $urlA,
        array $b,
        string $urlB,
    ): void {
        $responseA = $this->send($this->twoRoutes($a, $b), 'OPTIONS', $urlA);
        $responseB = $this->send($this->twoRoutes($a, $b), 'OPTIONS', $urlB);

        $this->assertSame(200, $responseA->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $responseA->getHeaderLine('Allow'));
        $this->assertSame(200, $responseB->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $responseB->getHeaderLine('Allow'));
    }

    private function getInAPostInB(): Application
    {
        $app = $this->newApp();
        $app->route()->get('/who', fn() => ['where' => 'a'])->setHost('a.example.com');
        $app->route()->post('/who', fn() => ['where' => 'b'])->setHost('b.example.com');
        return $app;
    }

    #[Test]
    public function different_methods_in_each_host_work(): void
    {
        $get = $this->send($this->getInAPostInB(), 'GET', 'http://a.example.com/who');
        $post = $this->send($this->getInAPostInB(), 'POST', 'http://b.example.com/who');

        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame('{"where":"a"}', (string) $get->getBody());
        $this->assertSame(200, $post->getStatusCode());
        $this->assertSame('{"where":"b"}', (string) $post->getBody());
    }

    #[Test]
    public function the_method_of_another_host_is_not_allowed(): void
    {
        $inA = $this->send($this->getInAPostInB(), 'POST', 'http://a.example.com/who');
        $inB = $this->send($this->getInAPostInB(), 'GET', 'http://b.example.com/who');

        $this->assertSame(405, $inA->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $inA->getHeaderLine('Allow'));
        $this->assertSame(405, $inB->getStatusCode());
        $this->assertSame('POST, OPTIONS', $inB->getHeaderLine('Allow'));
    }

    #[Test]
    public function options_only_lists_the_methods_of_that_host(): void
    {
        $inA = $this->send($this->getInAPostInB(), 'OPTIONS', 'http://a.example.com/who');
        $inB = $this->send($this->getInAPostInB(), 'OPTIONS', 'http://b.example.com/who');

        $this->assertSame(200, $inA->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $inA->getHeaderLine('Allow'));
        $this->assertSame(200, $inB->getStatusCode());
        $this->assertSame('POST, OPTIONS', $inB->getHeaderLine('Allow'));
    }

    public static function requestsToAFullyConditionedRoute(): array
    {
        return [
            'every condition met' => ['http://a.example.com:8080/who', 200],
            'another host' => ['http://c.example.com:8080/who', 404],
            'another scheme' => ['https://a.example.com:8080/who', 404],
            'another port' => ['http://a.example.com:9090/who', 404],
        ];
    }

    #[Test]
    #[DataProvider('requestsToAFullyConditionedRoute')]
    public function a_route_answers_only_when_the_request_meets_every_condition(string $url, int $status): void
    {
        $app = $this->newApp();
        $this->where($app->route()->get('/who', fn() => ['where' => 'a']), [
            'scheme' => 'http',
            'host' => 'a.example.com',
            'port' => 8080,
        ]);

        $response = $this->send($app, 'GET', $url);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Allow'));
    }

    #[Test]
    public function a_request_without_host_does_not_meet_a_host_condition(): void
    {
        $app = $this->newApp();
        $app->route()->get('/who', fn() => ['where' => 'a'])->setHost('a.example.com');

        $this->assertSame(404, $this->send($app, 'GET', '/who')->getStatusCode());
    }

    private function withAnOpenRoute(): Application
    {
        $app = $this->newApp();
        $app->route()->get('/open', fn() => ['open' => true]);
        $app->route()->get('/who', fn() => ['where' => 'a'])->setHost('a.example.com');
        return $app;
    }

    public static function openRequests(): array
    {
        return [
            'in the host of another route' => ['http://a.example.com/open', 200],
            'in any other host' => ['http://z.example.com/open', 200],
            'without a host' => ['/open', 200],
            'a route of a host, in another one' => ['http://z.example.com/who', 404],
        ];
    }

    #[Test]
    #[DataProvider('openRequests')]
    public function a_route_without_conditions_answers_everywhere(string $url, int $status): void
    {
        $this->assertSame($status, $this->send($this->withAnOpenRoute(), 'GET', $url)->getStatusCode());
    }

    private function groupedByHost(): Application
    {
        $app = $this->newApp();
        $app->route()->group('/api', function (RouteGroup $group): void {
            $group->get('/who', fn() => ['where' => 'a']);
        })->setHost('a.example.com');
        $app->route()->group('/api', function (RouteGroup $group): void {
            $group->get('/who', fn() => ['where' => 'b']);
        })->setHost('b.example.com');
        return $app;
    }

    #[Test]
    public function a_group_with_a_host_applies_it_to_its_routes(): void
    {
        $inA = $this->send($this->groupedByHost(), 'GET', 'http://a.example.com/api/who');
        $inB = $this->send($this->groupedByHost(), 'GET', 'http://b.example.com/api/who');
        $inC = $this->send($this->groupedByHost(), 'GET', 'http://c.example.com/api/who');
        $options = $this->send($this->groupedByHost(), 'OPTIONS', 'http://b.example.com/api/who');

        $this->assertSame('{"where":"a"}', (string) $inA->getBody());
        $this->assertSame('{"where":"b"}', (string) $inB->getBody());
        $this->assertSame(404, $inC->getStatusCode());
        $this->assertSame(200, $options->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $options->getHeaderLine('Allow'));
    }

    private function named(): Application
    {
        $app = $this->newApp();
        $app->route()->get('/a/users/{id:number}', fn() => ['where' => 'a'])
            ->setHost('a.example.com')->setName('users.a');
        $app->route()->get('/b/users/{id:number}', fn() => ['where' => 'b'])
            ->setHost('b.example.com')->setName('users.b');
        $app->route()->get('/health', fn() => Response::json(['ok' => true]));
        return $app;
    }

    #[Test]
    public function after_a_request_the_router_still_knows_every_route(): void
    {
        $app = $this->named();

        $response = $this->send($app, 'GET', 'http://a.example.com/a/users/7');

        $this->assertSame('{"where":"a"}', (string) $response->getBody());
        $router = $app->route();
        $this->assertCount(3, $router->getRoutes());
        $this->assertSame('b.example.com', $router->getNamedRoute('users.b')->getHost());
        $this->assertSame('a.example.com', $router->getNamedRoute('users.a')->getHost());
        $this->assertSame('/b/users/5', $router->generateUrl('users.b', ['id' => 5]));
        $this->assertSame('/a/users/5', $router->generateUrl('users.a', ['id' => 5]));
    }

    #[Test]
    public function the_router_knows_every_route_before_the_first_request_too(): void
    {
        $router = $this->named()->route();

        $this->assertCount(3, $router->getRoutes());
        $this->assertSame('/b/users/5', $router->generateUrl('users.b', ['id' => 5]));
    }

    #[Test]
    public function routes_are_frozen_after_the_first_request(): void
    {
        $app = $this->named();
        $this->send($app, 'GET', 'http://a.example.com/a/users/7');

        $this->expectException(\LogicException::class);
        $app->route()->getNamedRoute('users.a')->setHost('c.example.com');
    }

    #[Test]
    public function a_failing_preparation_leaves_every_route_visible(): void
    {
        $app = $this->newApp();
        $app->route()->get('/same', fn() => ['n' => 1]);
        $app->route()->get('/same', fn() => ['n' => 2]);
        $app->route()->get('/other', fn() => ['n' => 3])->setHost('z.example.com');

        $response = $this->send($app, 'GET', '/same');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(3, $app->route()->getRoutes());
    }
}
