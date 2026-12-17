<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Exceptions\InvalidConfigException;
use Touch\Http\Request;
use Touch\Http\Response;

class CoreBehaviorTest extends TestCase
{
    public static function badConfigs(): array
    {
        return [
            'env missing' => ['no-env.yml', 'env'],
            'env invalid' => ['invalid-env.yml', 'env'],
            'definitions not array' => ['definitions-not-array.yml', 'definitions key must be array'],
            'definitions file missing' => ['definitions-missing.yml', 'BadConfigs/./missing.php'],
            'debug not bool' => ['debug-not-bool.yml', "'debug' must be true or false"],
        ];
    }

    #[Test]
    #[DataProvider('badConfigs')]
    public function bad_config_throws(string $file, string $messagePart): void
    {
        $kernel = new Kernel("./tests/Integration/Fixtures/BadConfigs/{$file}");
        $kernel->build();
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage($messagePart);
        $kernel->getContainer()->get('config');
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
        $kernel = new Kernel('./config.example.yml');
        $kernel->build();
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
                'password' => null,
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
}
