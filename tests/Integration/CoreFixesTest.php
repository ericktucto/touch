<?php

namespace Touch\Tests\Integration;

use DI\ContainerBuilder;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Application;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Contracts\TerminableProvider;
use Touch\Core\Factories\ServerRequest as ServerRequestFactory;
use Touch\Core\Factories\TouchStrategy as TouchStrategyFactory;
use Touch\Core\Kernel;
use Touch\Exceptions\ConfigNotFoundException;
use Touch\Http\Request;
use Touch\Http\Router;
use Touch\Http\TouchStrategy;

class CoreFixesTest extends TestCase
{
    #[Test]
    public function request_from_globals_keeps_params(): void
    {
        $backup = [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES];
        try {
            $_SERVER = array_merge($_SERVER, [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/hello?a=1',
                'HTTP_HOST' => 'localhost',
            ]);
            $_GET = ['a' => '1'];
            $_COOKIE = ['session' => 'abc'];
            $_POST = ['name' => 'erick'];
            $_FILES = [];

            $request = ServerRequestFactory::create();
        } finally {
            [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES] = $backup;
        }

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('1', $request->query('a'));
        $this->assertSame(['session' => 'abc'], $request->getCookieParams());
        $this->assertSame(['name' => 'erick'], $request->getParsedBody());
        $this->assertSame([], $request->getUploadedFiles());
    }

    #[Test]
    public function body_can_be_read_many_times(): void
    {
        $request = new Request('POST', '/', [], '{"name":"erick"}');
        $this->assertSame('erick', $request->body('name'));
        $this->assertSame('erick', $request->body('name'));
        $this->assertSame(['name' => 'erick'], $request->body());
        $this->assertSame('erick', $request->body()['name']);
        $this->assertSame('x', $request->body('missing', 'x'));
    }

    #[Test]
    public function body_not_json_returns_default(): void
    {
        $request = new Request('POST', '/', [], 'not json');
        $this->assertSame([], $request->body());
        $this->assertSame('d', $request->body('a', 'd'));
    }

    #[Test]
    public function production_does_not_expose_clockwork(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $app = Application::create($kernel);
        $response = $app->handle(new ServerRequest('GET', '/__clockwork/algo'));
        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function core_does_not_define_clockwork_without_its_provider(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.debug.yml');
        $kernel->build();
        $known = $kernel->getContainer()->getKnownEntryNames();
        $this->assertNotContains(\Clockwork\Support\Vanilla\Clockwork::class, $known);
    }

    #[Test]
    public function missing_config_throws_with_path(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/nope/missing.yml');
        try {
            $kernel->build();
            $this->fail('Expected ConfigNotFoundException');
        } catch (ConfigNotFoundException $e) {
            $this->assertStringContainsString('./tests/Integration/Fixtures/nope/missing.yml', $e->getMessage());
        }
    }

    #[Test]
    public function missing_directory_looks_for_config_yml_inside(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/nope');
        try {
            $kernel->build();
            $this->fail('Expected ConfigNotFoundException');
        } catch (ConfigNotFoundException $e) {
            $this->assertStringContainsString('./tests/Integration/Fixtures/nope/config.yml', $e->getMessage());
        }
    }

    #[Test]
    public function providers_receive_builder_and_container(): void
    {
        $provider = new class extends AbstractServiceProvider {
            public mixed $registered = null;
            public mixed $booted = null;

            public function register(ContainerBuilder $builder): void
            {
                $this->registered = $builder;
            }

            public function boot(ContainerInterface $container): void
            {
                $this->booted = $container;
            }
        };
        $kernel = (new Kernel('./tests/Integration/Fixtures/config.yml'))->addProvider($provider);
        $kernel->build();

        $this->assertSame($kernel->getBuilder(), $provider->registered);
        $this->assertSame($kernel->getContainer(), $provider->booted);
    }

    #[Test]
    public function add_provider_keeps_order_and_is_chainable(): void
    {
        $log = new \ArrayObject();
        $make = fn(string $name) => new class ($name, $log) extends AbstractServiceProvider {
            public function __construct(private string $name, private \ArrayObject $log) {}

            public function register(ContainerBuilder $builder): void
            {
                $this->log[] = "register:{$this->name}";
            }

            public function boot(ContainerInterface $container): void
            {
                $this->log[] = "boot:{$this->name}";
            }
        };
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $result = $kernel->addProvider($make('a'), $make('b'))->addProvider($make('c'));
        $this->assertSame($kernel, $result);
        $this->assertCount(3, $kernel->getProviders());

        $kernel->build();

        $this->assertSame(
            ['register:a', 'register:b', 'register:c', 'boot:a', 'boot:b', 'boot:c'],
            $log->getArrayCopy(),
        );
    }

    #[Test]
    public function add_provider_after_build_throws(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $kernel->build();

        $this->expectException(\LogicException::class);
        $kernel->addProvider(new class extends AbstractServiceProvider {});
    }

    #[Test]
    public function add_provider_during_build_throws(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $kernel->addProvider(new class ($kernel) extends AbstractServiceProvider {
            public function __construct(private Kernel $kernel) {}

            public function register(ContainerBuilder $builder): void
            {
                $this->kernel->addProvider(new class extends AbstractServiceProvider {});
            }
        });

        $this->expectException(\LogicException::class);
        $kernel->build();
    }

    #[Test]
    public function creating_two_applications_with_one_kernel_throws(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        Application::create($kernel);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A kernel can only be built once: give each application its own Kernel');
        Application::create($kernel);
    }

    #[Test]
    public function the_container_of_a_kernel_that_was_not_built_throws(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Application::create()');
        $kernel->getContainer();
    }

    #[Test]
    public function an_application_made_with_new_has_no_kernel(): void
    {
        $request = new ServerRequest('GET', '/');
        $app = new Application(new Router(), $request);
        $calls = [
            'getContainer' => fn() => $app->getContainer(),
            'getKernel' => fn() => $app->getKernel(),
            'config' => fn() => $app->config('env'),
            'terminate' => fn() => $app->terminate($request, new PsrResponse()),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail("Expected {$name}() to throw");
            } catch (\LogicException $e) {
                $this->assertSame('Create the application with Application::create()', $e->getMessage());
            }
        }
    }

    #[Test]
    public function handle_does_not_call_terminate(): void
    {
        $terminable = new class extends AbstractServiceProvider implements TerminableProvider {
            public int $calls = 0;

            public function terminate(ServerRequestInterface $request, ResponseInterface $response): void
            {
                $this->calls++;
            }
        };
        $app = Application::create(
            (new Kernel('./tests/Integration/Fixtures/config.yml'))->addProvider($terminable),
        );

        $app->handle(new ServerRequest('GET', '/not-found'));

        $this->assertSame(0, $terminable->calls);
    }

    #[Test]
    public function application_terminate_calls_only_terminable_providers(): void
    {
        $terminable = new class extends AbstractServiceProvider implements TerminableProvider {
            public array $calls = [];

            public function terminate(ServerRequestInterface $request, ResponseInterface $response): void
            {
                $this->calls[] = [$request, $response];
            }
        };
        $kernel = (new Kernel('./tests/Integration/Fixtures/config.yml'))
            ->addProvider(new class extends AbstractServiceProvider {}, $terminable);
        $app = Application::create($kernel);
        $request = new ServerRequest('GET', '/');
        $response = new PsrResponse();

        $app->terminate($request, $response);

        $this->assertCount(1, $terminable->calls);
        $this->assertSame($request, $terminable->calls[0][0]);
        $this->assertSame($response, $terminable->calls[0][1]);
    }

    #[Test]
    public function touch_strategy_factory_builds(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');
        $kernel->build();
        $strategy = TouchStrategyFactory::create($kernel->getContainer());
        $this->assertInstanceOf(TouchStrategy::class, $strategy);
        $this->assertInstanceOf(
            ResponseFactoryInterface::class,
            $kernel->getContainer()->get(ResponseFactoryInterface::class),
        );
    }
}
