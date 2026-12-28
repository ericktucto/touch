<?php

namespace Touch\Tests\Plugin;

use Clockwork\Support\Vanilla\Clockwork;
use DI\CompiledContainer;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Mezzio\Session\SessionInterface;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Touch\Application;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Kernel;
use Touch\Plugin\Clockwork\ClockworkProvider;
use Touch\Plugin\Eloquent\EloquentProvider;
use Touch\Plugin\Monolog\MonologProvider;
use Touch\Plugin\Session\FormMiddleware;
use Touch\Plugin\Session\SessionProvider;
use Touch\Plugin\Session\SessionReport;
use Touch\Plugin\Session\SessionReporter;
use Touch\Plugin\Twig\EngineTemplate;
use Touch\Plugin\Twig\TwigProvider;
use Touch\Plugin\Whoops\WhoopsProvider;
use Touch\Tests\Plugin\Fixtures\Eloquent\User;
use Twig\Environment;
use Whoops\Run;

use function DI\create;

/**
 * Every plugin with the compiled container of PHP-DI (`enableCompilation()`). PHP-DI copies the code of each closure
 * into the compiled file and rejects those that use `$this`, so a provider that builds its definitions from its own
 * options has to do it without closures.
 */
class CompiledContainerTest extends TestCase
{
    private string $cache;
    private string $storage;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/touch-compiled-' . bin2hex(random_bytes(6));
        $this->storage = sys_get_temp_dir() . '/touch-clockwork-' . bin2hex(random_bytes(6));
        Model::unsetEventDispatcher();
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        $this->removeDirectory($this->cache);
        $this->removeDirectory($this->storage);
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
    // class name in one process would share the first one: each application needs its own class name.
    private function app(string $fixture, ServiceProvider ...$providers): Application
    {
        return $this->appWith($fixture, [], ...$providers);
    }

    /** @param array<string, mixed> $definitions */
    private function appWith(string $fixture, array $definitions, ServiceProvider ...$providers): Application
    {
        $kernel = new Kernel(__DIR__ . "/Fixtures/{$fixture}.yml");
        $kernel->getBuilder()
            ->addDefinitions([LoggerInterface::class => new NullLogger(), ...$definitions])
            ->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        $kernel->addProvider(...$providers);

        $app = Application::create($kernel);
        $this->assertInstanceOf(CompiledContainer::class, $app->getContainer());
        return $app;
    }

    /**
     * Clockwork options that keep what it records out of the project folder. Under the CLI it leaves the request time
     * at 0, so its random cleanup would delete what a test stored: 'storage_expiration' => false turns it off.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function clockworkOptions(array $options = []): array
    {
        return ['storage_files_path' => $this->storage, 'storage_expiration' => false, ...$options];
    }

    #[Test]
    public function twig_renders_a_template(): void
    {
        $app = $this->app('production', new TwigProvider());

        $response = $app->getContainer()->get(EngineTemplate::class)->render('users.index', ['name' => 'erick']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<h1>Hello erick</h1>', (string) $response->getBody());
    }

    #[Test]
    public function twig_reads_the_views_directory_from_the_config(): void
    {
        $app = $this->app('twig-custom-views', new TwigProvider());

        $response = $app->getContainer()->get(EngineTemplate::class)->render('index', ['name' => 'x']);

        $this->assertStringContainsString('<p>custom x</p>', (string) $response->getBody());
    }

    #[Test]
    public function twig_options_reach_the_environment(): void
    {
        $custom = $this->app('production', new TwigProvider(['strict_variables' => true, 'debug' => true]))
            ->getContainer()->get(Environment::class);
        $this->assertTrue($custom->isStrictVariables());
        $this->assertTrue($custom->isDebug());

        $default = $this->app('production', new TwigProvider())->getContainer()->get(Environment::class);
        $this->assertFalse($default->isStrictVariables());
        $this->assertFalse($default->isDebug());
    }

    #[Test]
    public function twig_views_must_be_a_string(): void
    {
        $container = $this->app('twig-views-not-string', new TwigProvider())->getContainer();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Config 'views' must be a string");
        $container->get(Environment::class);
    }

    #[Test]
    public function twig_draws_the_error_pages(): void
    {
        $app = $this->app('production', new TwigProvider(errorPages: true));

        $response = $app->handle(new ServerRequest('GET', '/nope', ['Accept' => 'text/html']));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('<h1>404 Not Found</h1>', (string) $response->getBody());
    }

    #[Test]
    public function clockwork_records_the_requests_with_debug_on(): void
    {
        $app = $this->app('testing-debug', new ClockworkProvider($this->clockworkOptions()));
        $app->route()->get('/ok', fn() => ['ok' => true]);

        $response = $app->handle(new ServerRequest('GET', '/ok'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame('', $response->getHeaderLine('X-Clockwork-Id'));
    }

    #[Test]
    public function clockwork_options_are_merged_over_the_defaults(): void
    {
        $app = $this->app('testing-debug', new ClockworkProvider($this->clockworkOptions([
            'register_helpers' => false,
            'web' => ['enable' => '/debugbar', 'path' => false],
        ])));

        $clockwork = $app->getContainer()->get(Clockwork::class);
        $config = (new \ReflectionProperty(Clockwork::class, 'config'))->getValue($clockwork);

        $this->assertIsArray($config);
        $this->assertTrue($config['enable']);
        $this->assertFalse($config['register_helpers']);
        $this->assertSame(['enable' => '/debugbar', 'path' => false], $config['web']);
        $this->assertSame($this->storage, $config['storage_files_path']);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function clockwork_is_not_loaded_without_debug(): void
    {
        $this->app('production', new ClockworkProvider($this->clockworkOptions()));

        $this->assertFalse(class_exists(Clockwork::class, false), 'itsgoingd/clockwork must not be loaded');
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function eloquent_models_work_against_sqlite_memory(): void
    {
        $app = $this->app('eloquent-sqlite-memory', new EloquentProvider());
        $app->getContainer()->get(ConnectionResolverInterface::class)->connection()
            ->statement('create table users (id integer primary key autoincrement, name varchar)');

        User::create(['name' => 'erick']);

        $this->assertSame(1, User::query()->count());
        $manager = $app->getContainer()->get(Manager::class);
        $this->assertSame($manager->getDatabaseManager(), Model::getConnectionResolver());
    }

    #[Test]
    public function whoops_registers_its_handlers_with_debug_on(): void
    {
        $app = $this->app('testing-debug', new WhoopsProvider());

        $run = $app->getContainer()->get(Run::class);
        try {
            $this->assertInstanceOf(Run::class, $run);
            $this->assertNotEmpty($run->getHandlers());
        } finally {
            $run->unregister();
        }
    }

    #[Test]
    public function whoops_draws_the_500_of_a_route(): void
    {
        $app = $this->app('testing-debug', new WhoopsProvider());
        try {
            $app->route()->get('/boom', function (): never {
                throw new \RuntimeException('SQLSTATE broken');
            });

            $response = $app->handle(new ServerRequest('GET', '/boom', ['Accept' => 'text/html']));

            $this->assertSame(500, $response->getStatusCode());
            $this->assertStringContainsString('Whoops! There was an error.', (string) $response->getBody());
        } finally {
            $app->getContainer()->get(Run::class)->unregister();
        }
    }

    #[Test]
    public function monolog_is_the_logger_of_the_container(): void
    {
        $kernel = new Kernel(__DIR__ . '/Fixtures/production.yml');
        $kernel->getBuilder()->enableCompilation($this->cache, 'CompiledContainer' . bin2hex(random_bytes(6)));
        $kernel->addProvider(new MonologProvider());
        $container = Application::create($kernel)->getContainer();

        $this->assertInstanceOf(CompiledContainer::class, $container);
        $this->assertInstanceOf(Logger::class, $container->get(LoggerInterface::class));
        $this->assertSame($container->get(Logger::class), $container->get(LoggerInterface::class));
    }

    #[Test]
    public function sessions_reach_the_routes(): void
    {
        $app = $this->app('production', new SessionProvider(['persistence' => ['ext' => ['non_locking' => true]]]));
        $app->route()->get('/api', fn(ServerRequestInterface $request) => [
            'session' => $request->getAttribute(SessionInterface::class) instanceof SessionInterface,
        ]);

        $response = $app->handle(new ServerRequest('GET', '/api'));

        $this->assertSame('{"session":true}', (string) $response->getBody());
    }

    #[Test]
    public function sessions_reach_the_routes_with_a_cache(): void
    {
        $provider = new SessionProvider(['persistence' => ['cache' => ['pool' => 'sessions', 'lifetime' => 60]]]);
        $app = $this->appWith('production', ['sessions' => create(ArrayAdapter::class)], $provider);
        $app->route()->get('/api', function (ServerRequestInterface $request) {
            $request->getAttribute(SessionInterface::class)->set('user', 'ana');
            return ['ok' => true];
        });

        $response = $app->handle(new ServerRequest('GET', '/api'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith(ini_get('session.name') . '=', $response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function session_reports_reach_their_listeners(): void
    {
        $app = $this->app('production', new SessionProvider());
        $reports = [];
        $reporter = $app->getContainer()->get(SessionReporter::class);
        $reporter->listen(function (SessionReport $report) use (&$reports): void {
            $reports[] = $report;
        });
        $app->route()->get('/api', fn() => ['ok' => true]);

        $app->handle(new ServerRequest('GET', '/api'));

        $this->assertEquals([new SessionReport()], $reports);
    }

    #[Test]
    public function the_form_middleware_is_built_by_the_container(): void
    {
        $app = $this->app('production', new SessionProvider());
        $app->route()->post('/form', fn() => ['ok' => true])->lazyMiddleware(FormMiddleware::class);

        $response = $app->handle(new ServerRequest('POST', '/form'));

        $this->assertSame('{"ok":true}', (string) $response->getBody());
    }

    #[Test]
    public function sessions_add_the_form_functions_to_twig(): void
    {
        $twig = $this->app('production', new TwigProvider(), new SessionProvider())
            ->getContainer()->get(Environment::class);

        $this->assertNotNull($twig->getFunction('csrf_field'));
        $this->assertNotNull($twig->getFunction('csrf_token'));
        $this->assertNotNull($twig->getFunction('old'));
        $this->assertNotNull($twig->getFunction('errors'));
    }

    #[Test]
    public function clockwork_records_the_sessions(): void
    {
        $app = $this->app('testing-debug', new ClockworkProvider($this->clockworkOptions()), new SessionProvider());
        $app->route()->get('/api', fn() => ['ok' => true]);

        $response = $app->handle(new ServerRequest('GET', '/api'));

        $id = $response->getHeaderLine('X-Clockwork-Id');
        $recorded = json_decode((string) file_get_contents("{$this->storage}/{$id}.json"), true);
        $this->assertSame('Session', $recorded['userData']['session']['__meta']['title']);
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function every_plugin_together_with_debug_on(): void
    {
        $providers = [
            new WhoopsProvider(),
            new TwigProvider(['strict_variables' => true]),
            new EloquentProvider(),
            new ClockworkProvider($this->clockworkOptions()),
        ];
        $app = $this->app('eloquent-sqlite-memory-debug', ...$providers);
        try {
            $app->route()->get('/page', function () use ($app) {
                $app->getContainer()->get(ConnectionResolverInterface::class)->connection()->select('select 1');
                return $app->getContainer()->get(EngineTemplate::class)->render('users.index', ['name' => 'erick']);
            });

            $response = $app->handle(new ServerRequest('GET', '/page'));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString('<h1>Hello erick</h1>', (string) $response->getBody());
            $this->assertNotSame('', $response->getHeaderLine('X-Clockwork-Id'));
        } finally {
            $app->getContainer()->get(Run::class)->unregister();
        }
    }
}
