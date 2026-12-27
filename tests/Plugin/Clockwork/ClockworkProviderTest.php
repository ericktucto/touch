<?php

namespace Touch\Tests\Plugin\Clockwork;

use Clockwork\Support\Vanilla\Clockwork;
use GuzzleHttp\Psr7\ServerRequest;
use Helmich\JsonAssert\JsonAssertions;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Touch\Application;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Kernel;
use Touch\Plugin\Clockwork\ClockworkProvider;
use Touch\Plugin\Eloquent\EloquentProvider;
use Touch\Plugin\Session\SessionProvider;
use Touch\Plugin\Session\SessionReporter;
use Touch\Plugin\Twig\EngineTemplate;
use Touch\Plugin\Twig\TwigProvider;
use Touch\Tests\Plugin\Fixtures\Clockwork\CountingController;

class ClockworkProviderTest extends TestCase
{
    use JsonAssertions;

    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/touch-clockwork-' . uniqid();
        Model::unsetEventDispatcher();
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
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

    // Under the CLI Clockwork leaves the request time at 0, so its random cleanup would delete what the test stored:
    // 'storage_expiration' => false turns the cleanup off.
    // Clockwork vanilla represents one request: every request gets its own application.
    private function app(string $fixture, ServiceProvider ...$providers): Application
    {
        $kernel = new Kernel(__DIR__ . "/../Fixtures/{$fixture}.yml");
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => new NullLogger()]);
        $kernel->addProvider(...$providers, ...[new ClockworkProvider([
            'storage_files_path' => $this->storage,
            'storage_expiration' => false,
        ])]);
        $app = Application::create($kernel);
        $app->route()->get('/ok', fn() => ['ok' => true]);
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('secret');
        });
        return $app;
    }

    private function get(Application $app, string $path): ResponseInterface
    {
        return $app->handle(new ServerRequest('GET', $path));
    }

    /** @return array<string, mixed> */
    private function stored(string $fixture, ResponseInterface $response, ServiceProvider ...$providers): array
    {
        $id = $response->getHeaderLine('X-Clockwork-Id');
        $this->assertNotSame('', $id);
        $stored = $this->get($this->app($fixture, ...$providers), "/__clockwork/{$id}");
        $this->assertSame(200, $stored->getStatusCode());
        $data = json_decode((string) $stored->getBody(), true);
        $this->assertIsArray($data);
        return $data;
    }

    #[Test]
    #[RunInSeparateProcess]
    public function does_not_load_clockwork_without_debug(): void
    {
        $this->app('production');
        $this->assertFalse(class_exists(Clockwork::class, false), 'itsgoingd/clockwork must not be loaded');
    }

    #[Test]
    public function without_debug_nothing_is_exposed_or_recorded(): void
    {
        $this->assertSame(404, $this->get($this->app('production'), '/__clockwork/x')->getStatusCode());
        $this->assertSame(404, $this->get($this->app('production'), '/clockwork')->getStatusCode());
        $response = $this->get($this->app('production'), '/ok');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('X-Clockwork-Id'));
        $this->assertDirectoryDoesNotExist($this->storage);
    }

    #[Test]
    public function records_a_matched_route_with_its_controller(): void
    {
        $response = $this->get($this->app('local'), '/ok?a=1');

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->stored('local', $response);
        $this->assertSame('/ok?a=1', $data['uri']);
        $this->assertSame(200, $data['responseStatus']);
        $this->assertSame('Closure', $data['controller']);
    }

    #[Test]
    public function names_the_controller_without_building_it(): void
    {
        CountingController::$built = 0;
        $app = $this->app('local');
        $app->route()
            ->get('/guarded', [CountingController::class, 'show'])
            ->middleware(new class implements \Psr\Http\Server\MiddlewareInterface {
                public function process(
                    \Psr\Http\Message\ServerRequestInterface $request,
                    \Psr\Http\Server\RequestHandlerInterface $handler,
                ): ResponseInterface {
                    return \Touch\Http\Response::json(['message' => 'Forbidden'], 403);
                }
            });

        $response = $this->get($app, '/guarded');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, CountingController::$built, 'Clockwork must not build a controller the request skipped');
        $data = $this->stored('local', $response);
        $this->assertSame(CountingController::class . '@show', $data['controller']);
    }

    #[Test]
    public function records_a_request_answered_by_a_wrapper_before_the_router(): void
    {
        $app = $this->app('local');
        $app->route()->wrap(new class implements \Psr\Http\Server\MiddlewareInterface {
            public function process(
                \Psr\Http\Message\ServerRequestInterface $request,
                \Psr\Http\Server\RequestHandlerInterface $handler,
            ): ResponseInterface {
                return \Touch\Http\Response::json(['message' => 'Too Many Requests'], 429);
            }
        });

        $response = $this->get($app, '/ok');

        $this->assertSame(429, $response->getStatusCode());
        $data = $this->stored('local', $response);
        $this->assertSame(429, $data['responseStatus']);
    }

    #[Test]
    public function works_with_debug_outside_local(): void
    {
        $response = $this->get($this->app('testing-debug'), '/ok');
        $this->assertTrue($response->hasHeader('X-Clockwork-Id'));
    }

    #[Test]
    public function records_not_found_without_controller(): void
    {
        $response = $this->get($this->app('local'), '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $data = $this->stored('local', $response);
        $this->assertSame(404, $data['responseStatus']);
        $this->assertNull($data['controller']);
    }

    #[Test]
    public function records_a_throwing_route_as_500(): void
    {
        $response = $this->get($this->app('local'), '/boom');

        $this->assertSame(500, $response->getStatusCode());
        $data = $this->stored('local', $response);
        $this->assertSame(500, $data['responseStatus']);
        $this->assertSame('Closure', $data['controller']);
    }

    #[Test]
    public function serves_the_web_without_writing_files_in_the_project(): void
    {
        $project = dirname(__DIR__, 3);
        $before = $this->tree($project);

        $response = $this->get($this->app('local'), '/clockwork');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('<html', strtolower((string) $response->getBody()));
        $this->assertSame($before, $this->tree($project));
    }

    #[Test]
    public function only_takes_its_own_web_path(): void
    {
        $app = $this->app('local');
        $app->route()->get('/clockworkfoo', fn() => ['mine' => true]);

        $response = $this->get($app, '/clockworkfoo');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"mine":true}', (string) $response->getBody());
    }

    /** @return list<string> */
    private function tree(string $dir): array
    {
        $files = [];
        $skip = ['vendor', '.git', 'node_modules'];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            fn(\SplFileInfo $file): bool => !in_array($file->getFilename(), $skip, true),
        ));
        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);
        return $files;
    }

    #[Test]
    public function collects_twig_views_when_twig_is_registered(): void
    {
        $app = $this->app('testing-debug', new TwigProvider());
        $app->route()->get('/page', fn() => $app->getContainer()->get(EngineTemplate::class)
            ->render('users.index', ['name' => 'erick']));

        $response = $this->get($app, '/page');

        $this->assertStringContainsString('Hello erick', (string) $response->getBody());
        $data = $this->stored('testing-debug', $response, new TwigProvider());
        $this->assertNotEmpty($data['viewsData']);
    }

    #[Test]
    public function without_twig_provider_twig_is_not_defined(): void
    {
        $app = $this->app('testing-debug');
        $this->assertSame(200, $this->get($app, '/ok')->getStatusCode());
        $this->assertNotContains(\Twig\Environment::class, $app->getContainer()->getKnownEntryNames());
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function collects_eloquent_queries_without_enabling_model_events(): void
    {
        $fixture = 'eloquent-sqlite-memory-debug';
        $app = $this->app($fixture, new EloquentProvider());
        $app->route()->get('/query', function () use ($app): array {
            $connection = $app->getContainer()->get(Manager::class)->getConnection();
            $connection->statement('create table users (id integer primary key, name varchar)');
            return $connection->select('select name from users where id = ?', [1]);
        });

        $response = $this->get($app, '/query');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull(Model::getEventDispatcher());
        $data = $this->stored($fixture, $response, new EloquentProvider());
        $queries = array_column($data['databaseQueries'], 'query');
        $this->assertContains('SELECT name FROM users WHERE id = 1', $queries);
        $this->assertNull(Model::getEventDispatcher());
    }

    #[Test]
    public function registered_before_eloquent_it_does_not_enable_model_events(): void
    {
        $kernel = new Kernel(__DIR__ . '/../Fixtures/eloquent-sqlite-memory-debug.yml');
        $kernel->addProvider(
            new ClockworkProvider(['storage_files_path' => $this->storage, 'storage_expiration' => false]),
            new EloquentProvider(),
        );
        $kernel->build();

        $this->assertNull(Model::getEventDispatcher());
        $this->assertNotNull(Model::getConnectionResolver());
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function reuses_the_model_event_dispatcher_when_the_user_configured_one(): void
    {
        $dispatcher = new \Illuminate\Events\Dispatcher();
        Model::setEventDispatcher($dispatcher);

        $this->app('eloquent-sqlite-memory-debug', new EloquentProvider());

        $this->assertSame($dispatcher, Model::getEventDispatcher());
        $this->assertTrue($dispatcher->hasListeners(\Illuminate\Database\Events\QueryExecuted::class));
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function collectingOptions(): array
    {
        return [
            'enabled' => [[], true],
            'disabled' => [['enable' => false], false],
            'disabled but collecting' => [['enable' => false, 'collect_data_always' => true], true],
            'enabled by the request' => [['enable' => null], true],
        ];
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[DataProvider('collectingOptions')]
    public function asks_for_the_sessions_only_if_it_will_record_them(array $options, bool $listening): void
    {
        $kernel = new Kernel(__DIR__ . '/../Fixtures/testing-debug.yml');
        $kernel->addProvider(
            new SessionProvider(),
            new ClockworkProvider(['storage_files_path' => $this->storage, 'storage_expiration' => false, ...$options]),
        );

        $app = Application::create($kernel);

        $this->assertSame($listening, $app->getContainer()->get(SessionReporter::class)->isListening());
    }
}
