<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Route;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingController;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingHandler;
use Touch\Tests\Integration\Fixtures\Arguments\InvokableGreeting;
use Touch\Tests\Integration\Fixtures\Controllers\UncreatableController;

/** Router::handlerOf() gives the handler as it was defined: the controller fixture throws if it is created. */
class RouteHandlerTest extends TestCase
{
    public static function handlers(): array
    {
        return [
            'closure' => [fn() => []],
            'class and method' => [[UncreatableController::class, 'show']],
            'class::method' => [UncreatableController::class . '::show'],
            'invokable class' => [UncreatableController::class],
            'object and method' => [[new GreetingController(), 'greet']],
            'invokable object' => [new InvokableGreeting()],
        ];
    }

    #[Test]
    #[DataProvider('handlers')]
    public function it_gives_the_handler_as_defined(callable|array|string $handler): void
    {
        $router = $this->app()->route();
        $route = $router->get('/users', $handler);

        $this->assertSame($handler, $router->handlerOf($route));
    }

    #[Test]
    public function a_request_handler_comes_with_its_method(): void
    {
        $router = $this->app()->route();
        $handler = new GreetingHandler();
        $route = $router->get('/users', $handler);

        $this->assertSame([$handler, 'handle'], $router->handlerOf($route));
    }

    #[Test]
    public function it_reads_the_routes_of_a_group(): void
    {
        $router = $this->app()->route();
        $router->group('/api', function (RouteGroup $group): void {
            $group->get('/users', [UncreatableController::class, 'show']);
        });

        $routes = $router->getRoutes();

        $this->assertCount(1, $routes);
        $this->assertSame([UncreatableController::class, 'show'], $router->handlerOf($routes[0]));
    }

    #[Test]
    public function it_reads_the_routes_of_a_route_class(): void
    {
        $router = $this->app()->route();
        $router->group('/api', new class extends Route {
            protected function routes(RouteGroup $group): void
            {
                $group->get('/users', [UncreatableController::class, 'show']);
            }
        });

        $routes = $router->getRoutes();

        $this->assertCount(1, $routes);
        $this->assertSame([UncreatableController::class, 'show'], $router->handlerOf($routes[0]));
    }

    #[Test]
    public function it_reads_a_handler_after_a_request_was_served(): void
    {
        $app = $this->app();
        $app->route()->get('/ping', fn() => []);
        $route = $app->route()->get('/users', [UncreatableController::class, 'show']);

        $app->handle(new ServerRequest('GET', '/ping'));

        $this->assertSame([UncreatableController::class, 'show'], $app->route()->handlerOf($route));
    }

    #[Test]
    public function an_options_request_adds_no_route(): void
    {
        $app = $this->app();
        $route = $app->route()->get('/users', [UncreatableController::class, 'show']);

        $response = $app->handle(new ServerRequest('OPTIONS', '/users'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$route], $app->route()->getRoutes());
    }

    private function app(): Application
    {
        return Application::create(new Kernel(__DIR__ . '/Fixtures/config.yml'));
    }
}
