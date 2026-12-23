<?php

namespace Touch\Tests\Plugin\Twig;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\Http\Exception\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\ValidationException;
use Touch\Plugin\Twig\TwigProvider;
use Touch\Tests\Integration\Fixtures\ArrayLogger;

class ErrorPagesTest extends TestCase
{
    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    private const string NOT_FOUND = '{"type":"about:blank","title":"Not Found","status":404}';

    private ArrayLogger $logger;

    private function app(TwigProvider $provider, string $config = 'production'): Application
    {
        $this->logger = new ArrayLogger();
        $kernel = new Kernel(__DIR__ . "/../Fixtures/{$config}.yml");
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $this->logger]);
        $kernel->addProvider($provider);
        $app = Application::create($kernel);
        $app->route()->get('/ok', fn(): array => ['ok' => true]);
        $app->route()->get('/boom', function (): never {
            throw new RuntimeException('SQLSTATE secret');
        });
        $app->route()->get('/bad', function (): never {
            throw new BadRequestException('<script>alert(1)</script>');
        });
        $app->route()->get('/invalid', function (): never {
            throw new ValidationException(['name' => ['Name is required', 'Name is <b>short</b>']]);
        });
        return $app;
    }

    private function get(Application $app, string $path, string $accept = self::BROWSER): ResponseInterface
    {
        return $app->handle(new ServerRequest('GET', $path, ['Accept' => $accept]));
    }

    private function assertHtmlPage(ResponseInterface $response, int $status): string
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('Accept', $response->getHeaderLine('Vary'));
        return (string) $response->getBody();
    }

    #[Test]
    public function without_error_pages_nothing_changes(): void
    {
        $response = $this->get($this->app(new TwigProvider()), '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    #[Test]
    public function a_browser_gets_the_page_of_touch(): void
    {
        $body = $this->assertHtmlPage($this->get($this->app(new TwigProvider(errorPages: true)), '/nope'), 404);

        $this->assertStringStartsWith('<!doctype html>', $body);
        $this->assertStringContainsString('<html lang="en">', $body);
        $this->assertStringContainsString('<title>404 Not Found</title>', $body);
        $this->assertStringContainsString('<h1>404 Not Found</h1>', $body);
        $this->assertStringContainsString('</html>', $body);
        $this->assertStringNotContainsString('<section>', $body);
        $this->assertStringNotContainsString('<ul>', $body);
    }

    #[Test]
    public function any_accept_still_gets_problem_json(): void
    {
        $response = $this->get($this->app(new TwigProvider(errorPages: true)), '/nope', '*/*');

        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function the_template_of_the_status_wins_over_the_general_one(): void
    {
        $app = $this->app(new TwigProvider(errorPages: true), 'error-pages');

        $body = $this->assertHtmlPage($this->get($app, '/nope'), 404);
        $this->assertStringContainsString('<p>user 404</p>', $body);
        $this->assertStringNotContainsString('user error', $body);

        $body = $this->assertHtmlPage($this->get($app, '/boom'), 500);
        $this->assertStringContainsString('<p>user error</p>', $body);
    }

    #[Test]
    public function the_templates_of_the_application_work_with_strict_variables(): void
    {
        $app = $this->app(new TwigProvider(['strict_variables' => true], errorPages: true), 'error-pages');

        $body = $this->assertHtmlPage($this->get($app, '/nope'), 404);
        $this->assertStringContainsString(
            'status=404 title=Not Found detail=none errors=0 exception=none',
            $body,
        );

        $body = $this->assertHtmlPage($this->get($app, '/invalid'), 422);
        $this->assertStringContainsString('status=422 title=Unprocessable Entity detail=', $body);
        $this->assertStringContainsString('<p>name: Name is required, Name is &lt;b&gt;short&lt;/b&gt;</p>', $body);
    }

    #[Test]
    public function the_exception_reaches_the_templates_of_the_application_with_debug(): void
    {
        $app = $this->app(new TwigProvider(['strict_variables' => true], errorPages: true), 'error-pages-debug');

        $body = $this->assertHtmlPage($this->get($app, '/boom'), 500);

        $this->assertStringContainsString('exception=RuntimeException', $body);
    }

    #[Test]
    public function the_page_of_touch_works_with_strict_variables(): void
    {
        $provider = new TwigProvider(['strict_variables' => true], errorPages: true);
        $app = $this->app($provider, 'testing-debug');

        $this->assertHtmlPage($this->get($app, '/nope'), 404);
        $this->assertHtmlPage($this->get($app, '/bad'), 400);
        $this->assertHtmlPage($this->get($app, '/invalid'), 422);
        $this->assertHtmlPage($this->get($app, '/boom'), 500);
    }

    #[Test]
    public function the_422_lists_the_errors(): void
    {
        $body = $this->assertHtmlPage($this->get($this->app(new TwigProvider(errorPages: true)), '/invalid'), 422);

        $this->assertStringContainsString('<li>name', $body);
        $this->assertStringContainsString('<li>Name is required</li>', $body);
        $this->assertStringContainsString('<li>Name is &lt;b&gt;short&lt;/b&gt;</li>', $body);
    }

    #[Test]
    public function the_500_does_not_show_the_exception_without_debug(): void
    {
        $body = $this->assertHtmlPage($this->get($this->app(new TwigProvider(errorPages: true)), '/boom'), 500);

        $this->assertStringContainsString('<h1>500 Internal Server Error</h1>', $body);
        $this->assertStringNotContainsString('SQLSTATE secret', $body);
        $this->assertStringNotContainsString('RuntimeException', $body);
    }

    #[Test]
    public function the_500_shows_the_exception_with_debug(): void
    {
        $app = $this->app(new TwigProvider(errorPages: true), 'testing-debug');

        $body = $this->assertHtmlPage($this->get($app, '/boom'), 500);

        $this->assertStringContainsString('<h2>RuntimeException</h2>', $body);
        $this->assertStringContainsString('<p>SQLSTATE secret</p>', $body);
        $this->assertStringContainsString(__FILE__ . ':', $body);
        $this->assertStringContainsString('<pre>#0 ', $body);
    }

    public static function autoescape(): array
    {
        return ['on' => [[]], 'off' => [['autoescape' => false]]];
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[DataProvider('autoescape')]
    public function the_page_of_touch_escapes_once(array $options): void
    {
        $app = $this->app(new TwigProvider($options, errorPages: true));

        $body = $this->assertHtmlPage($this->get($app, '/bad'), 400);

        $this->assertStringContainsString('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $body);
        $this->assertStringNotContainsString('<script>', $body);
    }

    #[Test]
    public function a_broken_template_answers_problem_json_and_is_logged(): void
    {
        $app = $this->app(new TwigProvider(errorPages: true), 'error-pages-broken');

        $response = $this->get($app, '/nope');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertCount(1, $this->logger->records);
        $this->assertStringStartsWith(
            'HTML error page failed: Twig\Error\SyntaxError:',
            $this->logger->records[0]['message'],
        );
    }

    #[Test]
    public function a_missing_views_directory_only_affects_the_error_pages(): void
    {
        $app = $this->app(new TwigProvider(errorPages: true), 'error-pages-no-views');

        $this->assertSame(200, $this->get($app, '/ok')->getStatusCode());
        $this->assertSame([], $this->logger->records);

        $response = $this->get($app, '/nope');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(self::NOT_FOUND, (string) $response->getBody());
        $this->assertStringStartsWith(
            'HTML error page failed: Twig\Error\LoaderError:',
            $this->logger->records[0]['message'],
        );
    }
}
