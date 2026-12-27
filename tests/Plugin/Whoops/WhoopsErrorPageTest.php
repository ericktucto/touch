<?php

namespace Touch\Tests\Plugin\Whoops;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Plugin\Whoops\WhoopsErrorPage;
use Touch\Plugin\Whoops\WhoopsProvider;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/** The page of a route drawn in process, under the CLI. */
class WhoopsErrorPageTest extends TestCase
{
    private ArrayLogger $logger;
    private Application $app;
    private Run $run;

    protected function setUp(): void
    {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel(__DIR__ . '/../Fixtures/testing-debug.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger]);
        $kernel->addProvider(new WhoopsProvider());
        $this->app = Application::create($kernel);
        $this->app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE broken');
        });
        /** @var Run $run */
        $run = $this->app->getContainer()->get(Run::class);
        $this->run = $run;
    }

    protected function tearDown(): void
    {
        $this->run->unregister();
    }

    private function boom(): ResponseInterface
    {
        return $this->app->handle(new ServerRequest('GET', '/boom', ['Accept' => 'text/html']));
    }

    #[Test]
    public function the_run_is_left_as_it_was(): void
    {
        $this->run->sendHttpCode(503);
        $status = http_response_code();
        $buffers = ob_get_level();

        $body = (string) $this->boom()->getBody();

        $this->assertStringContainsString('SQLSTATE broken', $body);
        $this->assertTrue($this->run->writeToOutput());
        $this->assertTrue($this->run->allowQuit());
        $this->assertSame(503, $this->run->sendHttpCode());
        $this->assertSame($status, http_response_code());
        $this->assertSame($buffers, ob_get_level());
        $handler = $this->run->getHandlers()[0];
        $this->assertInstanceOf(PrettyPageHandler::class, $handler);
        $this->assertFalse($handler->handleUnconditionally());
    }

    #[Test]
    public function the_handlers_of_the_application_see_the_errors_of_the_routes(): void
    {
        $seen = [];
        $this->run->pushHandler(function (Throwable $exception) use (&$seen): void {
            $seen[] = $exception->getMessage();
        });

        $this->boom();

        $this->assertSame(['SQLSTATE broken'], $seen);
    }

    #[Test]
    public function the_passwords_of_the_session_and_the_environment_are_hidden(): void
    {
        $env = $_ENV;
        $session = $_SESSION ?? null;
        // Random: the page shows the code of this file, which is in the stack.
        $secrets = [bin2hex(random_bytes(8)), bin2hex(random_bytes(8))];
        $visible = bin2hex(random_bytes(8));
        $_ENV['DB_PASS'] = $secrets[0];
        $_SESSION = ['old' => ['password' => $secrets[1]], 'name' => $visible];
        try {
            $body = (string) $this->boom()->getBody();
        } finally {
            $_ENV = $env;
            $this->restoreSession($session);
        }

        $this->assertStringContainsString($visible, $body);
        $this->assertStringNotContainsString($secrets[0], $body);
        $this->assertStringNotContainsString($secrets[1], $body);
    }

    #[Test]
    public function the_keys_hidden_in_a_request_are_not_hidden_in_the_next(): void
    {
        $session = $_SESSION ?? null;
        $visible = bin2hex(random_bytes(8));
        try {
            $_SESSION = ['box' => ['password' => 'x']];
            $this->boom();
            $_SESSION = ['box' => $visible];
            $body = (string) $this->boom()->getBody();
        } finally {
            $this->restoreSession($session);
        }

        $this->assertStringContainsString($visible, $body);
    }

    /** @param array<array-key, mixed>|null $session null if there was no $_SESSION */
    private function restoreSession(?array $session): void
    {
        if ($session === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $session;
        }
    }

    #[Test]
    public function the_run_is_restored_when_a_handler_throws(): void
    {
        $this->run->sendHttpCode(503);
        $pretty = $this->run->getHandlers()[0];
        $this->assertInstanceOf(PrettyPageHandler::class, $pretty);
        $this->run->pushHandler(function (): never {
            throw new LogicException('handler broken');
        });
        $buffers = ob_get_level();

        try {
            (new WhoopsErrorPage($this->app->getContainer()))->render(
                new ServerRequest('GET', '/boom'),
                new Response(500),
                new RuntimeException('SQLSTATE broken'),
            );
            $this->fail('The exception of the handler should come out');
        } catch (LogicException $exception) {
            $this->assertSame('handler broken', $exception->getMessage());
        }

        $this->assertTrue($this->run->writeToOutput());
        $this->assertTrue($this->run->allowQuit());
        $this->assertSame(503, $this->run->sendHttpCode());
        $this->assertFalse($pretty->handleUnconditionally());
        $this->assertSame($buffers, ob_get_level());
    }

    #[Test]
    public function without_a_handler_that_draws_the_error_is_answered_as_without_whoops(): void
    {
        $this->run->clearHandlers();

        $response = $this->boom();

        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(
            'Debug error page failed: RuntimeException: No Whoops handler drew a page',
            $this->logger->records[1]['message'],
        );
    }
}
