<?php

namespace Touch\Tests\Integration;

use DI\CompiledContainer;
use DI\ContainerBuilder;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Touch\Application;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Kernel;
use Touch\Tests\Integration\Fixtures\Arguments\GreetingController;
use Touch\Tests\Integration\Fixtures\Definitions\Objects\Foo;

use function DI\factory;

/**
 * The compiled container of PHP-DI (`enableCompilation()`). PHP-DI copies the code of every closure into the compiled
 * file and rejects those that use `$this`, so a definition that is not compilable only shows up when the container is
 * compiled.
 */
class CompiledContainerTest extends TestCase
{
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/touch-compiled-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->cache);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            is_dir("{$dir}/{$entry}") ? $this->removeDirectory("{$dir}/{$entry}") : unlink("{$dir}/{$entry}");
        }
        rmdir($dir);
    }

    // PHP-DI loads the compiled file only if the class does not exist yet, so two containers compiled with the same
    // class name in one process would share the first one: each test needs its own class name and directory.
    private function app(): Application
    {
        $kernel = new Kernel(__DIR__ . '/Fixtures/config.prod.yml');
        $kernel->getBuilder()->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        $app = Application::create($kernel);
        $app->route()->get('/ping', fn(): array => ['pong' => true]);
        return $app;
    }

    private function handle(Application $app, string $method, string $path): ResponseInterface
    {
        return $app->handle(new ServerRequest($method, $path));
    }

    #[Test]
    public function the_application_runs_on_a_compiled_container(): void
    {
        $app = $this->app();

        $this->assertInstanceOf(CompiledContainer::class, $app->getContainer());
        $this->assertCount(1, glob("{$this->cache}/CompiledContainer*.php") ?: []);
    }

    #[Test]
    public function path_and_config_are_the_ones_of_the_project(): void
    {
        $container = $this->app()->getContainer();

        $this->assertSame(__DIR__ . '/Fixtures', $container->get('path'));
        $this->assertSame('production', $container->get('config')->get('env'));
        $this->assertSame(__DIR__ . '/Fixtures', $container->get('config')->get('app.project_dir'));
    }

    #[Test]
    public function routes_answer_200_404_and_405(): void
    {
        $app = $this->app();

        $ok = $this->handle($app, 'GET', '/ping');
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('{"pong":true}', (string) $ok->getBody());

        $this->assertSame(404, $this->handle($app, 'GET', '/missing')->getStatusCode());

        $notAllowed = $this->handle($app, 'POST', '/ping');
        $this->assertSame(405, $notAllowed->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $notAllowed->getHeaderLine('Allow'));
    }

    #[Test]
    public function the_definitions_of_config_yml_work_on_a_compiled_container(): void
    {
        $kernel = new Kernel(__DIR__ . '/Fixtures/Definitions');
        $kernel->getBuilder()->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        $container = Application::create($kernel)->getContainer();

        $this->assertInstanceOf(CompiledContainer::class, $container);
        $this->assertTrue($container->get(Foo::class)->isFoo());
    }

    #[Test]
    public function an_argument_resolver_of_the_definitions_works_on_a_compiled_container(): void
    {
        $kernel = new Kernel(__DIR__ . '/Fixtures/Arguments');
        $kernel->getBuilder()->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        $app = Application::create($kernel);
        $app->route()->get('/greet', [GreetingController::class, 'greet']);

        $response = $this->handle($app, 'GET', '/greet');

        $this->assertInstanceOf(CompiledContainer::class, $app->getContainer());
        $this->assertSame('{"hello":"ana"}', (string) $response->getBody());
    }

    public static function containerModes(): array
    {
        return ['not compiled' => [false], 'compiled' => [true]];
    }

    #[Test]
    #[DataProvider('containerModes')]
    public function the_definitions_of_config_yml_override_the_ones_of_a_provider(bool $compiled): void
    {
        $provider = new class extends AbstractServiceProvider {
            public function register(ContainerBuilder $builder): void
            {
                $builder->addDefinitions([
                    Foo::class => factory([self::class, 'foo']),
                ]);
            }

            public static function foo(): Foo
            {
                return new class implements Foo {
                    public function isFoo(): bool
                    {
                        return false;
                    }
                };
            }
        };
        $kernel = (new Kernel(__DIR__ . '/Fixtures/Definitions'))->addProvider($provider);
        if ($compiled) {
            $kernel->getBuilder()->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        }

        $this->assertTrue(Application::create($kernel)->getContainer()->get(Foo::class)->isFoo());
    }

    #[Test]
    public function config_yml_is_read_again_by_a_container_that_is_already_compiled(): void
    {
        $project = $this->cache . '/project';
        mkdir($project, recursive: true);
        $class = 'CompiledContainer' . bin2hex(random_bytes(6));
        $build = function (string $name) use ($project, $class): Application {
            file_put_contents("{$project}/config.yml", "env: testing\nname: {$name}\n");
            $kernel = new Kernel($project);
            $kernel->getBuilder()->enableCompilation($this->cache, $class);
            return Application::create($kernel);
        };

        $first = $build('first');
        $compiled = "{$this->cache}/{$class}.php";
        $written = fileinode($compiled);
        $second = $build('second');
        clearstatcache();

        // PHP-DI writes the file through a temporary one that it renames: another inode means it compiled again.
        $this->assertSame($written, fileinode($compiled));
        $this->assertSame('first', $first->config('name'));
        $this->assertInstanceOf($class, $second->getContainer());
        $this->assertSame('second', $second->config('name'));
    }

    #[Test]
    public function a_server_writes_the_compiled_container_on_the_first_request_and_loads_it_on_the_second(): void
    {
        putenv('TOUCH_COMPILED_DIR=' . $this->cache);
        try {
            $server = BuiltInServer::start(__DIR__ . '/Fixtures/Compiled');
        } finally {
            putenv('TOUCH_COMPILED_DIR');
        }

        try {
            $this->assertFileDoesNotExist("{$this->cache}/CompiledContainer.php");

            $first = $server->request('GET', '/info');
            $this->assertSame(200, $first->status, $first->body . $server->log());
            $this->assertFileExists("{$this->cache}/CompiledContainer.php");
            $written = (string) fileinode("{$this->cache}/CompiledContainer.php");

            $second = $server->request('GET', '/info');
            $this->assertSame(200, $second->status, $second->body . $server->log());
            clearstatcache();
            // PHP-DI writes the file through a temporary one that it renames: another inode means it compiled again.
            $this->assertSame($written, (string) fileinode("{$this->cache}/CompiledContainer.php"));
            $this->assertSame($first->json(), $second->json());
            $this->assertSame(
                ['container' => 'CompiledContainer', 'path' => __DIR__ . '/Fixtures', 'env' => 'testing'],
                $second->json(),
            );

            $this->assertSame(404, $server->request('GET', '/missing')->status);
            $this->assertSame(405, $server->request('POST', '/info')->status);
        } finally {
            $server->stop();
        }
    }
}
