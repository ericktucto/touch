<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception\BadRequestException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Touch\Application;
use Touch\Core\Factories\TouchStrategy as StrategyFactory;
use Touch\Core\Kernel;
use Touch\Log\ErrorLogLogger;
use Touch\Tests\Integration\Fixtures\ArrayLogger;

class ErrorLoggingTest extends TestCase
{
    private function app(ArrayLogger $logger): Application
    {
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $logger]);
        $app = Application::create($kernel);
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });
        $app->route()->get('/bad', function (): never {
            throw new BadRequestException('Invalid id');
        });
        $app->route()->post('/only-post', fn() => []);
        return $app;
    }

    #[Test]
    public function logs_the_500_with_the_exception(): void
    {
        $logger = new ArrayLogger();
        $response = $this->app($logger)->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(1, $logger->records);
        $this->assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        $this->assertSame('Uncaught RuntimeException: SQLSTATE secret', $logger->records[0]['message']);
        $this->assertInstanceOf(RuntimeException::class, $logger->records[0]['context']['exception']);
    }

    #[Test]
    public function does_not_log_404_405_nor_http_exceptions(): void
    {
        $logger = new ArrayLogger();
        $app = $this->app($logger);

        $this->assertSame(404, $app->handle(new ServerRequest('GET', '/nope'))->getStatusCode());
        $this->assertSame(405, $app->handle(new ServerRequest('GET', '/only-post'))->getStatusCode());
        $this->assertSame(400, $app->handle(new ServerRequest('GET', '/bad'))->getStatusCode());
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function broken_logger_does_not_change_the_response(): void
    {
        $response = $this->app(new ArrayLogger(true))->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            '{"type":"about:blank","title":"Internal Server Error","status":500}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function strategy_factory_uses_the_container_logger(): void
    {
        $logger = new ArrayLogger();
        $strategy = StrategyFactory::create($this->app($logger)->getContainer());
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('from handler');
            }
        };

        $response = $strategy->getThrowableHandler()->process(new ServerRequest('GET', '/'), $handler);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(1, $logger->records);
        $this->assertSame('Uncaught RuntimeException: from handler', $logger->records[0]['message']);
    }

    #[Test]
    public function without_container_logger_500_goes_to_error_log(): void
    {
        $app = Application::create(new Kernel('./tests/Integration/Fixtures/config.prod.yml'));
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });

        $this->expectErrorLog();
        $response = $app->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(500, $response->getStatusCode());
    }

    #[Test]
    public function error_log_logger_writes_level_message_and_exception(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'touch-log');
        $original = ini_set('error_log', $tmp);
        try {
            (new ErrorLogLogger())->error('Failed {what} for {id} ({exception})', [
                'what' => 'job',
                'id' => 7,
                'obj' => new \stdClass(),
                'exception' => new RuntimeException('kaboom'),
            ]);
        } finally {
            ini_set('error_log', $original === false ? '' : $original);
        }
        $content = (string) file_get_contents($tmp);
        unlink($tmp);

        $this->assertStringContainsString('[error] Failed job for 7 ({exception})', $content);
        $this->assertStringContainsString('RuntimeException: kaboom', $content);
        $this->assertStringContainsString('#0', $content);
    }

    /** What error_log() writes while $log runs. */
    private function writtenToErrorLog(callable $log): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'touch-log');
        $original = ini_set('error_log', $tmp);
        try {
            $log();
        } finally {
            ini_set('error_log', $original === false ? '' : $original);
        }
        $content = (string) file_get_contents($tmp);
        unlink($tmp);

        return $content;
    }

    #[Test]
    public function a_message_with_line_breaks_is_one_line_so_it_cannot_forge_records(): void
    {
        $content = $this->writtenToErrorLog(
            fn() => (new ErrorLogLogger())->error("Login failed for bob\r\n[error] forged"),
        );

        $this->assertSame(1, substr_count($content, "\n"), 'one record is one line');
        $this->assertStringContainsString('[error] Login failed for bob\r\n[error] forged', $content);
    }

    #[Test]
    public function control_characters_are_written_as_hex_escapes_but_the_tab_is_kept(): void
    {
        $content = $this->writtenToErrorLog(
            fn() => (new ErrorLogLogger())->error("\x1b[31mred\x1b[0m\tok\0\x7f"),
        );

        $this->assertStringContainsString('[error] \x1b[31mred\x1b[0m' . "\t" . 'ok\x00\x7f', $content);
        $this->assertStringNotContainsString("\x1b", $content);
        $this->assertStringNotContainsString("\0", $content);
        $this->assertStringNotContainsString("\x7f", $content);
    }

    #[Test]
    public function an_exception_with_its_trace_is_written_complete_in_one_line(): void
    {
        $exception = new RuntimeException("kaboom\n[error] forged");
        $content = $this->writtenToErrorLog(
            fn() => (new ErrorLogLogger())->error('Uncaught {class}', ['class' => 'x', 'exception' => $exception]),
        );

        $this->assertSame(1, substr_count($content, "\n"), 'one record is one line');
        $this->assertStringContainsString('[error] Uncaught x\nRuntimeException: kaboom\n[error] forged in ', $content);
        $this->assertStringContainsString('\nStack trace:\n#0 ', $content);
        $this->assertStringContainsString('{main}', $content);
    }
}
