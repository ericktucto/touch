<?php

namespace Touch\Tests\Plugin\Monolog;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\FallbackGroupHandler;
use Monolog\Handler\GroupHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Monolog\MonologProvider;

class MonologProviderTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/touch-monolog-' . bin2hex(random_bytes(6));
        mkdir($this->project);
    }

    protected function tearDown(): void
    {
        foreach (['logs', ''] as $directory) {
            foreach (array_filter(glob("{$this->project}/{$directory}/*") ?: [], 'is_file') as $file) {
                unlink($file);
            }
        }
        if (is_dir("{$this->project}/logs")) {
            rmdir("{$this->project}/logs");
        }
        rmdir($this->project);
    }

    private function app(string $yaml = ''): Application
    {
        file_put_contents("{$this->project}/config.yml", "env: testing\n{$yaml}");
        $kernel = new Kernel($this->project);
        $kernel->addProvider(new MonologProvider());

        return Application::create($kernel);
    }

    private function logger(Application $app): Logger
    {
        $logger = $app->getContainer()->get(LoggerInterface::class);
        $this->assertInstanceOf(Logger::class, $logger);

        return $logger;
    }

    private function log(string $file = 'app.log'): string
    {
        return (string) file_get_contents("{$this->project}/{$file}");
    }

    #[Test]
    public function by_default_it_logs_everything_to_stderr_on_the_app_channel(): void
    {
        $app = $this->app();

        $logger = $this->logger($app);
        $this->assertSame($logger, $app->getContainer()->get(Logger::class));
        $this->assertSame('app', $logger->getName());
        $group = $logger->getHandlers()[0];
        $this->assertInstanceOf(FallbackGroupHandler::class, $group);
        [$handler, $fallback] = (new ReflectionProperty(GroupHandler::class, 'handlers'))->getValue($group);
        $this->assertInstanceOf(StreamHandler::class, $handler);
        $this->assertInstanceOf(ErrorLogHandler::class, $fallback);
        $this->assertSame('php://stderr', $handler->getUrl());
        $this->assertSame(Level::Debug, $handler->getLevel());
    }

    #[Test]
    public function a_relative_path_is_of_the_directory_of_the_config(): void
    {
        $app = $this->app("logging:\n  path: ./logs/app.log\n  channel: api\n");

        $this->logger($app)->info('Ready', ['id' => 5]);

        $this->assertStringContainsString('api.INFO: Ready {"id":5}', $this->log('logs/app.log'));
    }

    #[Test]
    public function a_record_is_one_line_also_with_data_of_the_client(): void
    {
        $app = $this->app("logging:\n  path: app.log\n");

        $this->logger($app)->error(
            "bad\r\n[2026-01-01] app.INFO: forged \x1b[31m",
            ['exception' => new RuntimeException("first\nsecond")],
        );

        $log = $this->log();
        $this->assertSame(1, substr_count($log, "\n"));
        $this->assertStringNotContainsString("\x1b", $log);
        $this->assertStringNotContainsString("\r", $log);
        $this->assertStringContainsString('[stacktrace]', $log);
    }

    #[Test]
    public function json_writes_one_object_per_record(): void
    {
        $app = $this->app("logging:\n  path: app.log\n  format: json\n");

        $this->logger($app)->warning("two\nlines", ['exception' => new RuntimeException('Broken')]);

        $lines = explode("\n", trim($this->log()));
        $this->assertCount(1, $lines);
        $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame("two\nlines", $record['message']);
        $this->assertSame('WARNING', $record['level_name']);
        $this->assertSame('app', $record['channel']);
        $this->assertSame('Broken', $record['context']['exception']['message']);
        $this->assertNotEmpty($record['context']['exception']['trace']);
    }

    #[Test]
    public function what_is_below_the_level_is_not_written(): void
    {
        $app = $this->app("logging:\n  path: app.log\n  level: WARNING\n");

        $this->logger($app)->info('Too low');
        $this->logger($app)->error('High enough');

        $this->assertStringNotContainsString('Too low', $this->log());
        $this->assertStringContainsString('High enough', $this->log());
    }

    #[Test]
    public function the_options_can_come_from_environment_variables(): void
    {
        $app = $this->app("logging:\n  path: \${TOUCH_T_LOG_PATH:-app.log}\n  level: \${TOUCH_T_LEVEL:-error}\n");

        $this->logger($app)->error('From the default');

        $this->assertStringContainsString('From the default', $this->log());
    }

    #[Test]
    public function a_500_of_a_route_reaches_the_log(): void
    {
        $app = $this->app("logging:\n  path: app.log\n");
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('Database is down');
        });

        $response = $app->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('app.ERROR: Uncaught RuntimeException: Database is down', $this->log());
    }

    /** @return array<string, array{string, string}> */
    public static function formats(): array
    {
        return [
            'line' => ['line', 'app.ERROR: Uncaught RuntimeException: Database is down'],
            'json' => ['json', '"message":"Uncaught RuntimeException: Database is down"'],
        ];
    }

    #[Test]
    #[DataProvider('formats')]
    public function a_record_that_cannot_be_written_goes_to_error_log(string $format, string $expected): void
    {
        // A directory cannot be created inside a file.
        $app = $this->app("logging:\n  path: config.yml/app.log\n  format: {$format}\n");
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('Database is down');
        });
        $previous = ini_set('error_log', "{$this->project}/php.log");
        try {
            $response = $app->handle(new ServerRequest('GET', '/boom'));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertSame(500, $response->getStatusCode());
        $log = $this->log('php.log');
        $this->assertStringContainsString($expected, $log);
        $this->assertSame(1, substr_count($log, "\n"));
    }

    #[Test]
    public function a_logger_of_the_definitions_wins(): void
    {
        file_put_contents(
            "{$this->project}/definitions.php",
            '<?php return [Psr\Log\LoggerInterface::class => DI\create(Psr\Log\NullLogger::class)];',
        );

        $app = $this->app("definitions:\n  - definitions.php\n");

        $this->assertInstanceOf(NullLogger::class, $app->getContainer()->get(LoggerInterface::class));
    }

    /** @return array<string, array{string, string}> */
    public static function wrongOptions(): array
    {
        return [
            'not a map' => ['logging: app.log', "'logging' must be a map"],
            'an unknown option' => ["logging:\n  file: app.log", "Unknown option of config 'logging': file"],
            'an unknown level' => ["logging:\n  level: verbose", "'logging.level' must be one of"],
            'an unknown format' => ["logging:\n  format: xml", "'logging.format' must be"],
            'an empty path' => ["logging:\n  path: ''", "'logging.path' must be a text"],
            'a channel that is not a text' => ["logging:\n  channel: 5", "'logging.channel' must be a text"],
            'no level' => ["logging:\n  level:", "'logging.level' must be a text"],
        ];
    }

    #[Test]
    #[DataProvider('wrongOptions')]
    public function a_wrong_option_fails_when_the_application_is_created(string $yaml, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->app($yaml);
    }
}
