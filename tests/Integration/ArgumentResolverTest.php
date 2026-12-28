<?php

namespace Touch\Tests\Integration;

use Closure;
use GuzzleHttp\Psr7\ServerRequest;
use JsonSerializable;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use ReflectionFunction;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\ArgumentResolver;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Http\ValidationException;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingController;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingHandler;
use Touch\Tests\Integration\Fixtures\Arguments\InvokableGreeting;
use Touch\Tests\Integration\Fixtures\Arguments\RecordingResolver;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Touch\Tests\Integration\Fixtures\ErrorPages;

class ArgumentResolverTest extends TestCase
{
    private ArrayLogger $logger;

    private function app(?ArgumentResolver $resolver, array $definitions = []): Application
    {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel(__DIR__ . '/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger, ...$definitions]);
        if ($resolver !== null) {
            $kernel->getBuilder()->addDefinitions([ArgumentResolver::class => $resolver]);
        }
        return Application::create($kernel);
    }

    private function handle(Application $app, string $method, string $path): ResponseInterface
    {
        return $app->handle(new ServerRequest($method, $path));
    }

    private function rejecting(int $status): MiddlewareInterface
    {
        return new class ($status) implements MiddlewareInterface {
            public function __construct(private readonly int $status) {}

            #[\Override]
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                return Response::json([], $this->status);
            }
        };
    }

    #[Test]
    public function without_a_resolver_a_route_gets_the_request_and_the_path_parameters(): void
    {
        $app = $this->app(null);
        $received = [];
        $app->route()->get('/users/{id}', function (mixed ...$arguments) use (&$received): array {
            $received = $arguments;
            return [];
        });

        $app->handle(new Request('GET', '/users/7'));

        $this->assertCount(2, $received);
        $this->assertInstanceOf(Request::class, $received[0]);
        $this->assertSame('/users/7', $received[0]->getUri()->getPath());
        $this->assertSame(['id' => '7'], $received[1]);
    }

    public static function handlers(): array
    {
        return [
            'closure' => [fn(string $name): array => ['hello' => $name], Closure::class],
            'class and method' => [[GreetingController::class, 'greet'], GreetingController::class],
            'class::method' => [GreetingController::class . '::greet', GreetingController::class],
            'invokable class' => [InvokableGreeting::class, InvokableGreeting::class],
        ];
    }

    #[Test]
    #[DataProvider('handlers')]
    public function the_resolver_gets_the_resolved_route_and_chooses_its_arguments(
        callable|array|string $handler,
        string $class,
    ): void {
        $resolver = new RecordingResolver(fn(): array => ['ana']);
        $app = $this->app($resolver);
        $app->route()->get('/greet/{id}', $handler);

        $response = $this->handle($app, 'GET', '/greet/7');

        $this->assertSame('{"hello":"ana"}', (string) $response->getBody());
        $this->assertCount(1, $resolver->calls);
        $this->assertSame('/greet/7', $resolver->calls[0]['request']->getUri()->getPath());
        $this->assertSame(['id' => '7'], $resolver->calls[0]['args']);
        $resolved = $resolver->calls[0]['handler'];
        $this->assertInstanceOf($class, is_array($resolved) ? $resolved[0] : $resolved);
        if (is_array($resolved)) {
            $this->assertSame($app->getContainer()->get($class), $resolved[0]);
        }
        $parameters = (new ReflectionFunction(Closure::fromCallable($resolved)))->getParameters();
        $this->assertSame('name', $parameters[0]->getName());
    }

    #[Test]
    public function a_request_handler_is_given_as_its_handle_method(): void
    {
        $resolver = new RecordingResolver(
            fn(ServerRequestInterface $request): array => [$request->withAttribute('name', 'ana')],
        );
        $app = $this->app($resolver);
        $handler = new GreetingHandler();
        $app->route()->get('/greet', $handler);

        $response = $this->handle($app, 'GET', '/greet');

        $this->assertSame('{"hello":"ana"}', (string) $response->getBody());
        $this->assertSame([$handler, 'handle'], $resolver->calls[0]['handler']);
    }

    #[Test]
    public function the_arguments_can_be_given_by_parameter_name(): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => ['last' => 'b', 'first' => 'a']));
        $app->route()->get('/names', fn(string $first, string $last): array => [$first, $last]);

        $this->assertSame('["a","b"]', (string) $this->handle($app, 'GET', '/names')->getBody());
    }

    #[Test]
    public function with_null_the_route_is_called_as_usual(): void
    {
        $resolver = new RecordingResolver();
        $app = $this->app($resolver);
        $app->route()->get('/users/{id}', fn(Request $request, array $args): array => [
            'path' => $request->getUri()->getPath(),
            'id' => $args['id'],
        ]);

        $response = $app->handle(new Request('GET', '/users/7'));

        $this->assertSame('{"path":"\/users\/7","id":"7"}', (string) $response->getBody());
        $this->assertCount(1, $resolver->calls);
    }

    #[Test]
    public function a_validation_exception_of_the_resolver_is_a_422(): void
    {
        $app = $this->app(new RecordingResolver(
            fn(): never => throw new ValidationException(['name' => ['Name is required']]),
        ));
        $app->route()->post('/users', fn(): array => []);

        $response = $this->handle($app, 'POST', '/users');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertJsonValueEquals((string) $response->getBody(), '$.errors.name[0]', 'Name is required');
    }

    #[Test]
    public function a_malformed_json_body_read_by_the_resolver_is_a_400(): void
    {
        $app = $this->app(new RecordingResolver(fn(Request $request): array => [$request->body()]));
        $app->route()->post('/users', fn(array $data): array => $data);

        $response = $app->handle(new Request('POST', '/users', ['Content-Type' => 'application/json'], '{"a":'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function any_other_exception_of_the_resolver_is_a_logged_500(): void
    {
        $app = $this->app(new RecordingResolver(fn(): never => throw new RuntimeException('secret')));
        $app->route()->get('/users', fn(): array => []);

        $response = $this->handle($app, 'GET', '/users');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('secret', (string) $response->getBody());
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('Uncaught RuntimeException: secret', $this->logger->records[0]['message']);
    }

    public static function argumentsTheRouteCannotTake(): array
    {
        return [
            'unknown name' => [['name' => 'ana', 'nope' => 1]],
            'missing required' => [[]],
        ];
    }

    #[Test]
    #[DataProvider('argumentsTheRouteCannotTake')]
    public function arguments_the_route_cannot_take_are_a_logged_500(array $arguments): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => $arguments));
        $app->route()->get('/greet', fn(string $name): array => ['hello' => $name]);

        $response = $this->handle($app, 'GET', '/greet');

        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(1, $this->logger->records);
    }

    #[Test]
    public function an_empty_array_calls_the_route_with_no_arguments(): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => []));
        $app->route()->get('/count', fn(): array => ['count' => func_num_args()]);

        $this->assertSame('{"count":0}', (string) $this->handle($app, 'GET', '/count')->getBody());
    }

    #[Test]
    public function positional_arguments_can_be_followed_by_named_ones(): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => ['a', 'last' => 'b']));
        $app->route()->get('/names', fn(string $first, string $last): array => [$first, $last]);

        $this->assertSame('["a","b"]', (string) $this->handle($app, 'GET', '/names')->getBody());
    }

    #[Test]
    public function an_error_of_the_resolver_is_drawn_by_the_html_error_renderer(): void
    {
        $pages = new ErrorPages();
        $resolver = new RecordingResolver(
            fn(): never => throw new ValidationException(['name' => ['Name is required']]),
        );
        $app = $this->app($resolver, [HtmlErrorRenderer::class => $pages]);
        $app->route()->get('/users', fn(): array => []);

        $response = $app->handle(new ServerRequest('GET', '/users', ['Accept' => 'text/html']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('<h1>422</h1>', (string) $response->getBody());
        $this->assertSame(['name' => ['Name is required']], $pages->calls[0]['problem']['errors']);
    }

    #[Test]
    public function a_middleware_of_the_group_runs_before_the_resolver(): void
    {
        $resolver = new RecordingResolver();
        $app = $this->app($resolver);
        $app->route()->group(
            '/admin',
            fn(RouteGroup $group) => $group->get('/users', fn(): array => []),
            $this->rejecting(403),
        );

        $this->assertSame(403, $this->handle($app, 'GET', '/admin/users')->getStatusCode());
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function a_middleware_of_the_route_runs_before_the_resolver(): void
    {
        $resolver = new RecordingResolver();
        $app = $this->app($resolver);
        $app->route()->get('/private', fn(): array => [])->middleware($this->rejecting(401));

        $this->assertSame(401, $this->handle($app, 'GET', '/private')->getStatusCode());
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function the_automatic_options_answer_does_not_call_the_resolver(): void
    {
        $resolver = new RecordingResolver(fn(): array => ['ana']);
        $app = $this->app($resolver);
        $app->route()->get('/users', fn(): array => []);

        $response = $this->handle($app, 'OPTIONS', '/users');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function an_options_route_of_the_application_does_call_the_resolver(): void
    {
        $resolver = new RecordingResolver();
        $app = $this->app($resolver);
        $app->route()->options('/users', fn(): array => []);

        $this->handle($app, 'OPTIONS', '/users');

        $this->assertCount(1, $resolver->calls);
    }

    #[Test]
    public function a_head_request_calls_the_resolver_for_the_get_route(): void
    {
        $resolver = new RecordingResolver();
        $app = $this->app($resolver);
        $app->route()->get('/users', fn(): array => []);

        $this->assertSame(200, $this->handle($app, 'HEAD', '/users')->getStatusCode());
        $this->assertCount(1, $resolver->calls);
    }

    #[Test]
    public function what_the_route_returns_is_answered_as_usual(): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => []));
        $app->route()->get('/array', fn(): array => ['ok' => true]);
        $app->route()->get('/response', fn(): ResponseInterface => Response::html('<p>ok</p>'));

        $array = $this->handle($app, 'GET', '/array');
        $response = $this->handle($app, 'GET', '/response');

        $this->assertSame('{"ok":true}', (string) $array->getBody());
        $this->assertSame('application/json', $array->getHeaderLine('Content-Type'));
        $this->assertSame('<p>ok</p>', (string) $response->getBody());
        $this->assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
    }

    public static function returnedObjects(): array
    {
        $serializable = new class implements JsonSerializable {
            #[\Override]
            public function jsonSerialize(): array
            {
                return ['name' => 'ana'];
            }
        };

        return [
            'JsonSerializable' => [$serializable],
            'plain object' => [(object) ['name' => 'ana']],
        ];
    }

    #[Test]
    #[DataProvider('returnedObjects')]
    public function an_object_the_route_returns_is_answered_as_json(object $returned): void
    {
        $app = $this->app(new RecordingResolver(fn(): array => []));
        $app->route()->get('/user', fn(): object => $returned);

        $response = $this->handle($app, 'GET', '/user');

        $this->assertSame('{"name":"ana"}', (string) $response->getBody());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }
}
