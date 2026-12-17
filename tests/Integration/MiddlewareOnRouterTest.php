<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use League\Route\RouteGroup;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Tests\Integration\Fixtures\Middlewares\ApiKeyMiddleware;
use Touch\Tests\Integration\Fixtures\Definitions\Bar;
use Touch\Tests\Integration\Fixtures\Definitions\Objects\Foo;
use Touch\Tests\Integration\Fixtures\Middlewares\AuthMiddleware;
use Touch\Tests\Integration\Fixtures\Middlewares\DependentMiddleware;
use Touch\Tests\Integration\Fixtures\Middlewares\TagMiddleware;
use Touch\Tests\Integration\Fixtures\Middlewares\TraceFirst;
use Touch\Tests\Integration\Fixtures\Middlewares\TraceMiddleware;
use Touch\Tests\Integration\Fixtures\Middlewares\TraceSecond;
use Touch\Tests\Integration\Fixtures\Middlewares\TraceThird;
use Touch\Tests\Integration\TestCase;
use stdClass;

class MiddlewareOnRouterTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        TraceMiddleware::$log = [];
    }

    #[Test]
    public function use_container_to_create_middleware(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        $app->route()
            ->middleware(AuthMiddleware::class)
            ->get(
                '/api/hello',
                fn() => Response::json(['message' => 'hello']),
            );

        $request = new ServerRequest(
            'GET',
            '/api/hello',
            ['Authorization' => 'Bearer token'],
        );
        $this->assertEquals(200, $app->handle($request)->getStatusCode());
    }

    #[Test]
    public function denied_access(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        $app->route()
            ->get(
                '/api/hello',
                fn() => Response::json(['message' => 'hello']),
            )->middleware(new AuthMiddleware());

        $request = new ServerRequest('GET', '/api/hello');
        $response = $app->handle($request);
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(401, $response->getStatusCode());

        $string = $response->getBody()->getContents();
        $data = json_decode($string, true);
        $this->assertJsonValueEquals($data, '.message', 'Unauthorized');
    }

    #[Test]
    public function allowed_access(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        $app->route()
            ->middleware(new AuthMiddleware())
            ->get(
                '/api/hello',
                fn() => Response::json(['message' => 'hello']),
            );

        $request = new ServerRequest('GET', '/api/hello', [
            'Authorization' => 'Bearer token',
        ]);
        $response = $app->handle($request);
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertEquals(200, $response->getStatusCode());

        $string = $response->getBody()->getContents();
        $data = json_decode($string, true);
        $this->assertJsonValueEquals($data, '.message', 'hello');
    }

    #[Test]
    public function middleware_on_group(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        /*
        $app->route()
            ->group(
                '/api',
                fn(RouteGroup $group) => $group->get(
                    '/hello',
                    fn() => Response::json(['message' => 'hello']),
                ),
            )
            ->middleware($app->getContainer()->get(AuthMiddleware::class))
        */
        $app->route()
            ->group(
                '/api',
                fn(RouteGroup $group) => $group->get(
                    '/hello',
                    fn() => Response::json(['message' => 'hello']),
                ),
                AuthMiddleware::class,
            )
        ;
        $app->route()
            ->get(
                '/api/world',
                fn() => Response::json(['message' => 'world']),
            );

        $request = new ServerRequest(
            'GET',
            '/api/hello',
            ['Authorization' => 'Bearer token'],
        );
        $response = $app->handle($request);
        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getBody()->getContents(), true);
        $this->assertJsonValueEquals($data, '.message', 'hello');

        $request = new ServerRequest(
            'GET',
            '/api/world',
        );
        $response = $app->handle($request);
        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getBody()->getContents(), true);
        $this->assertJsonValueEquals($data, '.message', 'world');
    }


    #[Test]
    public function add_middleware_to_group(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        // AFTER
        $app->route()
            ->group(
                '/api/v1',
                fn(RouteGroup $group) => $group->get(
                    '/hello',
                    fn() => Response::json(['message' => 'hello']),
                ),
            )
            ->middleware($app->getContainer()->get(AuthMiddleware::class));

        // BY PARAMETER
        // NAMECLASS
        $app->route()
            ->group(
                '/api/v2',
                fn(RouteGroup $group) => $group->get(
                    '/world',
                    fn() => Response::json(['message' => 'hello']),
                ),
                ApiKeyMiddleware::class,
            );

        // MULTIPLE MIDDLEWARE
        $app->route()
            ->group(
                '/api/v3',
                fn(RouteGroup $group) => $group->get(
                    '/users',
                    fn() => Response::json(['message' => 'hello']),
                ),
                [AuthMiddleware::class,ApiKeyMiddleware::class],
            );

        $request = new ServerRequest(
            'GET',
            '/api/v1/hello',
            ['Authorization' => 'Bearer token'],
        );
        $response = $app->handle($request);
        $this->assertEquals(200, $response->getStatusCode());

        $request = new ServerRequest(
            'GET',
            '/api/v2/world',
            ['X-API-KEY' => 'key'],
        );
        $response = $app->handle($request);
        $this->assertEquals(200, $response->getStatusCode());


        $request = new ServerRequest(
            'GET',
            '/api/v3/users',
            [
                'X-API-KEY' => 'key',
                'Authorization' => 'Bearer token',
            ],
        );
        $response = $app->handle($request);
        $this->assertEquals(200, $response->getStatusCode());

        // each middleware of the array must be applied
        foreach ([['X-API-KEY' => 'key'], ['Authorization' => 'Bearer token']] as $headers) {
            $response = $app->handle(new ServerRequest('GET', '/api/v3/users', $headers));
            $this->assertEquals(401, $response->getStatusCode());
        }
        $response = $app->handle(new ServerRequest('GET', '/api/v3/users'));
        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function lazy_middleware_on_route_and_group_chained(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);

        $app->route()
            ->get('/r', fn() => Response::json(['message' => 'r']))
            ->lazyMiddleware(AuthMiddleware::class);
        $app->route()
            ->group('/g', fn(RouteGroup $g) => $g->get('/x', fn() => Response::json(['message' => 'x'])))
            ->lazyMiddlewares([AuthMiddleware::class, ApiKeyMiddleware::class]);

        $this->assertEquals(401, $app->handle(new ServerRequest('GET', '/r'))->getStatusCode());
        $this->assertEquals(
            200,
            $app->handle(new ServerRequest('GET', '/r', ['Authorization' => 'x']))->getStatusCode(),
        );
        $this->assertEquals(
            401,
            $app->handle(new ServerRequest('GET', '/g/x', ['Authorization' => 'x']))->getStatusCode(),
        );
        $this->assertEquals(
            200,
            $app->handle(new ServerRequest('GET', '/g/x', ['Authorization' => 'x', 'X-API-KEY' => 'k']))
                ->getStatusCode(),
        );
    }

    #[Test]
    public function global_middleware_accepts_array_in_order(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);
        $app->route()->middleware([TraceFirst::class, new TraceSecond(), TraceThird::class]);
        $app->route()->get('/a', fn() => Response::json(['message' => 'a']));

        $this->assertEquals(200, $app->handle(new ServerRequest('GET', '/a'))->getStatusCode());
        $this->assertSame([TraceFirst::class, TraceSecond::class, TraceThird::class], TraceMiddleware::$log);
    }

    #[Test]
    public function order_is_global_then_group_then_route(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $app = Application::create($kernel);
        $app->route()->middleware(TraceFirst::class);
        $app->route()
            ->group(
                '/g',
                fn(RouteGroup $g) => $g->get('/x', fn() => Response::json(['message' => 'x']))
                    ->lazyMiddleware(TraceThird::class),
                TraceSecond::class,
            );

        $this->assertEquals(200, $app->handle(new ServerRequest('GET', '/g/x'))->getStatusCode());
        $this->assertSame([TraceFirst::class, TraceSecond::class, TraceThird::class], TraceMiddleware::$log);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMiddleware(): array
    {
        return [
            'nonexistent class' => ['NoSuchClass'],
            'class that is not a middleware' => [stdClass::class],
        ];
    }

    #[Test]
    #[DataProvider('invalidMiddleware')]
    public function global_middleware_fails_on_registration(string $class): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.yml'));

        $this->expectException(InvalidArgumentException::class);
        $app->route()->middleware($class);
    }

    #[Test]
    #[DataProvider('invalidMiddleware')]
    public function group_middleware_fails_on_registration(string $class): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.yml'));

        $this->expectException(InvalidArgumentException::class);
        $app->route()->group('/g', fn(RouteGroup $g) => $g, $class);
    }

    #[Test]
    #[DataProvider('invalidMiddleware')]
    public function array_with_invalid_middleware_fails_on_registration(string $class): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.yml'));

        $this->expectException(InvalidArgumentException::class);
        $app->route()->middleware([AuthMiddleware::class, $class]);
    }

    private function appWithAlias(): Application
    {
        $kernel = $this->quietKernel('./tests/Integration/Fixtures/config.yml');
        $kernel->getBuilder()->addDefinitions([
            'auth' => fn() => new AuthMiddleware(),
            'broken' => fn() => new stdClass(),
        ]);
        return Application::create($kernel);
    }

    /**
     * @return array<string, array{callable(Application): mixed}>
     */
    public static function waysToUseAnAlias(): array
    {
        $handler = fn() => Response::json(['message' => 'x']);
        $routes = fn(RouteGroup $g) => $g->get('/x', $handler);
        return [
            'global' => [function (Application $app) use ($routes): void {
                $app->route()->middleware('auth');
                $app->route()->group('/g', $routes);
            }],
            'global array' => [function (Application $app) use ($routes): void {
                $app->route()->middleware([TraceFirst::class, 'auth']);
                $app->route()->group('/g', $routes);
            }],
            'group parameter' => [fn(Application $app) => $app->route()->group('/g', $routes, 'auth')],
            'group array' => [
                fn(Application $app) => $app->route()->group('/g', $routes, ['auth', new TraceSecond()]),
            ],
            'group lazyMiddleware' => [
                fn(Application $app) => $app->route()->group('/g', $routes)->lazyMiddleware('auth'),
            ],
            'route lazyMiddleware' => [
                fn(Application $app) => $app->route()->get('/g/x', $handler)->lazyMiddleware('auth'),
            ],
        ];
    }

    #[Test]
    #[DataProvider('waysToUseAnAlias')]
    public function middleware_can_be_a_container_alias(callable $register): void
    {
        $app = $this->appWithAlias();
        $register($app);

        $this->assertSame(401, $app->handle(new ServerRequest('GET', '/g/x'))->getStatusCode());
        $response = $app->handle(new ServerRequest('GET', '/g/x', ['Authorization' => 'x']));
        $this->assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function an_alias_that_is_not_a_middleware_is_a_500_and_never_skipped(): void
    {
        $app = $this->appWithAlias();
        $app->route()->middleware('broken');
        $app->route()->get('/x', fn() => Response::json(['message' => 'x']));

        $this->assertSame(500, $app->handle(new ServerRequest('GET', '/x'))->getStatusCode());
    }

    #[Test]
    public function the_registration_error_names_the_middleware(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("got 'atuh'");
        $this->appWithAlias()->route()->middleware('atuh');
    }

    #[Test]
    public function middleware_with_constructor_dependency_global(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $kernel->add(Foo::class, Bar::class);
        $app = Application::create($kernel);
        $app->route()->middleware(DependentMiddleware::class);
        $app->route()->get('/d', fn() => Response::json(['message' => 'd']));

        $response = $app->handle(new ServerRequest('GET', '/d'));
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('yes', $response->getHeaderLine('X-Foo'));
    }

    #[Test]
    public function middleware_with_constructor_dependency_in_group(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $kernel->add(Foo::class, Bar::class);
        $app = Application::create($kernel);
        $app->route()->group(
            '/g',
            fn(RouteGroup $g) => $g->get('/d', fn() => Response::json(['message' => 'd'])),
            DependentMiddleware::class,
        );

        $response = $app->handle(new ServerRequest('GET', '/g/d'));
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('yes', $response->getHeaderLine('X-Foo'));
    }

    #[Test]
    public function a_copy_of_the_request_made_by_a_middleware_is_still_a_request_of_touch(): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.yml'));
        $app->route()->middleware(TagMiddleware::class);
        $app->route()->post('/tagged', fn(Request $request) => Response::json([
            'tag' => $request->getAttribute('tag'),
            'name' => $request->body('name'),
        ]));

        $response = $app->handle(new Request('POST', '/tagged', [], '{"name":"erick"}'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['tag' => 'from-middleware', 'name' => 'erick'],
            json_decode((string) $response->getBody(), true),
        );
    }
}
