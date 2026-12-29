<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use stdClass;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Exceptions\InvalidConfigException;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Tests\Integration\Fixtures\ArrayLogger;

class CoreBehaviorTest extends TestCase
{
    public static function badConfigs(): array
    {
        return [
            'env missing' => ['no-env.yml', 'env'],
            'env invalid' => ['invalid-env.yml', 'env'],
            'definitions not array' => ['definitions-not-array.yml', 'definitions key must be array'],
            'definitions file missing' => ['definitions-missing.yml', 'BadConfigs/./missing.php'],
            'definitions file without array' => [
                'definitions-not-returning-array.yml',
                'Definitions file must return an array: ./tests/Integration/Fixtures/BadConfigs/./returns-string.php',
            ],
            'debug not bool' => ['debug-not-bool.yml', "'debug' must be true or false"],
        ];
    }

    #[Test]
    #[DataProvider('badConfigs')]
    public function bad_config_throws(string $file, string $messagePart): void
    {
        $kernel = new Kernel("./tests/Integration/Fixtures/BadConfigs/{$file}");
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($messagePart);
        $kernel->build();
    }

    public static function debugValues(): array
    {
        return [
            'local defaults to true' => ['config.local.yml', true],
            'testing defaults to false' => ['config.yml', false],
            'production defaults to false' => ['config.prod.yml', false],
            'explicit true in production' => ['config.prod-debug.yml', true],
        ];
    }

    #[Test]
    #[DataProvider('debugValues')]
    public function debug_config_value(string $file, bool $expected): void
    {
        $kernel = new Kernel("./tests/Integration/Fixtures/{$file}");
        $kernel->build();
        $this->assertSame($expected, $kernel->getContainer()->get('config')->get('debug'));
    }

    #[Test]
    public function example_config_is_read(): void
    {
        $env = $_ENV;
        $_ENV['DB_PASSWORD'] = 'secret';
        try {
            $kernel = new Kernel('./config.example.yml');
            $kernel->build();
        } finally {
            $_ENV = $env;
        }
        $config = $kernel->getContainer()->get('config');

        $this->assertSame('local', $config->get('env'));
        $this->assertTrue($config->get('debug'));
        $this->assertSame('./views', $config->get('views'));
        $this->assertSame([
            'mysql' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'dbname' => 'application',
                'user' => 'root',
                'password' => 'secret',
            ],
        ], $config->get('databases'));
    }

    #[Test]
    public function html_response(): void
    {
        $response = Response::html('<p>hi</p>', 201);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('text/html', $response->getHeaderLine('Content-Type'));
        $this->assertSame('<p>hi</p>', (string) $response->getBody());
    }

    #[Test]
    public function json_response_from_array_and_object(): void
    {
        $response = Response::json(['a' => 1], 202);
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('{"a":1}', (string) $response->getBody());

        $object = new stdClass();
        $object->b = 'x';
        $response = Response::json($object, 418);
        $this->assertSame(418, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('{"b":"x"}', (string) $response->getBody());
    }

    public static function dataThatIsNotJson(): array
    {
        return [
            'NAN' => [['a' => NAN]],
            'INF' => [['a' => INF]],
            'invalid UTF-8' => [['name' => "\xB1\x31"]],
            'a resource' => [['stream' => STDIN]],
        ];
    }

    #[Test]
    #[DataProvider('dataThatIsNotJson')]
    public function json_response_throws_when_the_data_cannot_be_encoded(array $data): void
    {
        $this->expectException(\JsonException::class);
        Response::json($data);
    }

    #[Test]
    public function json_response_throws_when_the_data_is_deeper_than_512_levels(): void
    {
        $data = [];
        for ($level = 0; $level < 513; $level++) {
            $data = [$data];
        }

        $this->expectException(\JsonException::class);
        Response::json($data);
    }

    #[Test]
    public function a_route_that_returns_json_that_cannot_be_encoded_answers_a_logged_500(): void
    {
        $logger = new ArrayLogger();
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $logger]);
        $app = Application::create($kernel);
        $app->route()->get('/bad-json', fn() => Response::json(['name' => "\xB1\x31"]));

        $response = $app->handle(new ServerRequest('GET', '/bad-json'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Internal Server Error","status":500}',
            (string) $response->getBody(),
        );
        $this->assertCount(1, $logger->records);
        $this->assertInstanceOf(\JsonException::class, $logger->records[0]['context']['exception']);
    }

    #[Test]
    public function unknown_route_is_404(): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.yml'));
        $response = $app->handle(new ServerRequest('GET', '/does-not-exist'));
        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function body_non_object_json_returns_default(): void
    {
        foreach (['[1,2]', '5', '"str"', 'true'] as $json) {
            $request = new Request('POST', '/', [], $json);
            $this->assertSame('d', $request->body('a', 'd'), $json);
        }
    }

    #[Test]
    public function the_application_gives_the_kernel_it_was_created_with(): void
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.yml');

        $this->assertSame($kernel, Application::create($kernel)->getKernel());
    }
}
