<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Touch\Application;
use Touch\Http\CorsMiddleware;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\Response;
use Touch\Http\ValidationException;

class CorsTest extends TestCase
{
    private const string ORIGIN = 'https://app.example.com';

    private function app(?CorsMiddleware $cors = null, bool $htmlErrors = false): Application
    {
        $kernel = $this->quietKernel('./tests/Integration/Fixtures/config.prod.yml');
        if ($htmlErrors) {
            $kernel->getBuilder()->addDefinitions([
                HtmlErrorRenderer::class => new class implements HtmlErrorRenderer {
                    public function render(
                        ServerRequestInterface $request,
                        ResponseInterface $response,
                        array $problem,
                        \Throwable $exception,
                    ): ResponseInterface {
                        return $response;
                    }
                },
            ]);
        }
        $app = Application::create($kernel);
        $app->route()->wrap($cors ?? new CorsMiddleware(origins: [self::ORIGIN, 'http://localhost:5173']));
        $app->route()->get('/ok', fn() => ['ok' => true]);
        $app->route()->post('/users', fn() => new PsrResponse(201, ['Location' => '/users/1']));
        $app->route()->get('/invalid', fn() => throw new ValidationException(['name' => ['Name is required']]));
        $app->route()->get('/boom', fn() => throw new RuntimeException('secret'));
        return $app;
    }

    /** @param array<string, string> $headers */
    private function send(Application $app, string $method, string $path, array $headers = []): ResponseInterface
    {
        return $app->handle(new ServerRequest($method, $path, $headers));
    }

    /** @param array<string, string> $extra */
    private function preflight(
        Application $app,
        string $origin = self::ORIGIN,
        string $path = '/ok',
        array $extra = ['Access-Control-Request-Headers' => 'authorization, content-type'],
    ): ResponseInterface {
        return $this->send(
            $app,
            'OPTIONS',
            $path,
            ['Origin' => $origin, 'Access-Control-Request-Method' => 'PUT', ...$extra],
        );
    }

    /** @return array<string, string> the headers of CORS and Vary */
    private function cors(ResponseInterface $response): array
    {
        $headers = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            if (str_starts_with(strtolower((string) $name), 'access-control-') || $name === 'Vary') {
                $headers[(string) $name] = $response->getHeaderLine((string) $name);
            }
        }
        ksort($headers);
        return $headers;
    }

    public static function allowedOrigins(): array
    {
        return [[self::ORIGIN], ['http://localhost:5173']];
    }

    #[Test]
    #[DataProvider('allowedOrigins')]
    public function an_allowed_origin_can_read_the_response(string $origin): void
    {
        $response = $this->send($this->app(), 'GET', '/ok', ['Origin' => $origin]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin'],
            $this->cors($response),
        );
    }

    public static function otherOrigins(): array
    {
        return [
            'other host' => ['https://evil.example.com'],
            'other scheme' => ['http://app.example.com'],
            'other port' => ['https://app.example.com:8443'],
            'longer' => ['https://app.example.com.evil.com'],
            'trailing slash' => ['https://app.example.com/'],
            'uppercase' => ['https://APP.example.com'],
            'null' => ['null'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('otherOrigins')]
    public function another_origin_gets_no_cors_headers(string $origin): void
    {
        $response = $this->send($this->app(), 'GET', '/ok', ['Origin' => $origin]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['Vary' => 'Origin'], $this->cors($response));
    }

    #[Test]
    public function a_request_without_origin_only_gets_vary(): void
    {
        $this->assertSame(['Vary' => 'Origin'], $this->cors($this->send($this->app(), 'GET', '/ok')));
    }

    #[Test]
    public function any_origin_without_credentials_gets_a_star_and_no_vary(): void
    {
        $app = $this->app(new CorsMiddleware(origins: ['*']));

        foreach ([['Origin' => self::ORIGIN], ['Origin' => 'null'], []] as $headers) {
            $this->assertSame(
                ['Access-Control-Allow-Origin' => '*'],
                $this->cors($this->send($app, 'GET', '/ok', $headers)),
            );
        }
        $preflight = $this->preflight($app);
        $this->assertSame(204, $preflight->getStatusCode());
        $this->assertSame('*', $preflight->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertFalse($preflight->hasHeader('Access-Control-Allow-Credentials'));
        $this->assertSame(
            'Access-Control-Request-Method, Access-Control-Request-Headers',
            $preflight->getHeaderLine('Vary'),
        );
    }

    #[Test]
    #[DataProvider('errors')]
    public function with_any_origin_the_errors_have_the_star_without_an_origin(
        string $method,
        string $path,
        int $status,
    ): void {
        $app = $this->app(new CorsMiddleware(origins: ['*'], exposedHeaders: ['Location']));

        $response = $this->send($app, $method, $path);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(
            ['Access-Control-Allow-Origin' => '*', 'Access-Control-Expose-Headers' => 'Location'],
            $this->cors($response),
        );
    }

    #[Test]
    public function with_any_origin_an_options_request_without_origin_reaches_the_router(): void
    {
        $app = $this->app(new CorsMiddleware(origins: ['*']));

        $response = $this->send($app, 'OPTIONS', '/ok', ['Access-Control-Request-Method' => 'PUT']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function the_null_origin_cannot_have_credentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("CORS origin 'null' cannot be used with credentials");

        new CorsMiddleware(origins: [self::ORIGIN, 'null'], credentials: true);
    }

    #[Test]
    public function any_origin_cannot_have_credentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("CORS origin '*' cannot be used with credentials");

        new CorsMiddleware(origins: ['*'], credentials: true);
    }

    #[Test]
    public function credentials_are_announced_to_the_allowed_origin_only(): void
    {
        $app = $this->app(new CorsMiddleware(origins: [self::ORIGIN], credentials: true));

        $expected = [
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Allow-Origin' => self::ORIGIN,
            'Vary' => 'Origin',
        ];
        $this->assertSame($expected, $this->cors($this->send($app, 'GET', '/ok', ['Origin' => self::ORIGIN])));
        $this->assertSame('true', $this->preflight($app)->getHeaderLine('Access-Control-Allow-Credentials'));
        $this->assertSame(
            ['Vary' => 'Origin'],
            $this->cors($this->send($app, 'GET', '/ok', ['Origin' => 'https://other.example.com'])),
        );
    }

    #[Test]
    public function the_null_origin_is_allowed_when_it_is_listed(): void
    {
        $app = $this->app(new CorsMiddleware(origins: ['null']));

        $response = $this->send($app, 'GET', '/ok', ['Origin' => 'null']);

        $this->assertSame('null', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function the_preflight_is_answered_with_what_it_asks_for(): void
    {
        $response = $this->preflight($this->app());

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
        $this->assertSame(
            [
                'Access-Control-Allow-Headers' => 'authorization, content-type',
                'Access-Control-Allow-Methods' => 'PUT',
                'Access-Control-Allow-Origin' => self::ORIGIN,
                'Vary' => 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
            ],
            $this->cors($response),
        );
    }

    #[Test]
    public function the_preflight_has_the_configured_methods_headers_and_max_age(): void
    {
        $app = $this->app(new CorsMiddleware(
            origins: [self::ORIGIN],
            methods: ['GET', 'DELETE'],
            headers: ['Authorization', 'X-Trace'],
            maxAge: 0,
        ));

        $this->assertSame(
            [
                'Access-Control-Allow-Headers' => 'Authorization, X-Trace',
                'Access-Control-Allow-Methods' => 'GET, DELETE',
                'Access-Control-Allow-Origin' => self::ORIGIN,
                'Access-Control-Max-Age' => '0',
                'Vary' => 'Origin',
            ],
            $this->cors($this->preflight($app)),
        );
    }

    #[Test]
    public function a_preflight_without_request_headers_allows_none(): void
    {
        $response = $this->preflight($this->app(), extra: []);

        $this->assertFalse($response->hasHeader('Access-Control-Allow-Headers'));
    }

    #[Test]
    public function empty_lists_of_methods_and_headers_send_nothing(): void
    {
        $response = $this->preflight($this->app(
            new CorsMiddleware(origins: [self::ORIGIN], methods: [], headers: []),
        ));

        $this->assertSame(
            ['Access-Control-Allow-Origin' => self::ORIGIN, 'Vary' => 'Origin'],
            $this->cors($response),
        );
    }

    #[Test]
    public function the_requested_method_is_sent_back_as_it_was_asked(): void
    {
        $response = $this->preflight($this->app(), extra: ['Access-Control-Request-Method' => 'patch']);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('patch', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }

    public static function varyOfTheRoute(): array
    {
        return [
            'same' => ['Origin', 'Origin'],
            'other case, in a list' => ['Accept-Encoding, origin', 'Accept-Encoding, origin'],
            'similar name' => ['X-Origin', 'X-Origin, Origin'],
        ];
    }

    #[Test]
    #[DataProvider('varyOfTheRoute')]
    public function vary_does_not_repeat_origin(string $vary, string $expected): void
    {
        $app = $this->app();
        $app->route()->get('/vary', fn() => new PsrResponse(200, ['Vary' => $vary]));

        $response = $this->send($app, 'GET', '/vary', ['Origin' => self::ORIGIN]);

        $this->assertSame($expected, $response->getHeaderLine('Vary'));
    }

    #[Test]
    public function wrapping_twice_does_not_repeat_vary(): void
    {
        $app = $this->app();
        $app->route()->wrap(new CorsMiddleware(origins: [self::ORIGIN]));

        $response = $this->send($app, 'GET', '/ok', ['Origin' => self::ORIGIN]);

        $this->assertSame(['Origin'], $response->getHeader('Vary'));
    }

    private function requireAuthorization(Application $app): void
    {
        $app->route()->middleware(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface
            {
                return $request->hasHeader('Authorization')
                    ? $next->handle($request)
                    : Response::json(['message' => 'Unauthorized'], 401);
            }
        });
    }

    #[Test]
    public function the_preflight_does_not_reach_the_middleware_of_the_router(): void
    {
        $app = $this->app();
        $this->requireAuthorization($app);

        $this->assertSame(204, $this->preflight($app)->getStatusCode());
        $response = $this->send($app, 'GET', '/ok', ['Origin' => self::ORIGIN]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function the_preflight_of_another_origin_goes_on_to_the_router(): void
    {
        $app = $this->app();

        $response = $this->preflight($app, 'https://evil.example.com');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $response->getHeaderLine('Vary'));

        $this->requireAuthorization($app);
        $this->assertSame(401, $this->preflight($app, 'https://evil.example.com')->getStatusCode());
    }

    #[Test]
    public function an_options_request_that_is_not_a_preflight_reaches_the_router(): void
    {
        $response = $this->send($this->app(), 'OPTIONS', '/ok', ['Origin' => self::ORIGIN]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET, HEAD, OPTIONS', $response->getHeaderLine('Allow'));
        $this->assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public static function errors(): array
    {
        return [
            'not found' => ['GET', '/nope', 404],
            'method not allowed' => ['DELETE', '/ok', 405],
            'validation' => ['GET', '/invalid', 422],
            'server error' => ['GET', '/boom', 500],
        ];
    }

    #[Test]
    #[DataProvider('errors')]
    public function the_errors_have_the_cors_headers(string $method, string $path, int $status): void
    {
        $app = $this->app(new CorsMiddleware(origins: [self::ORIGIN], exposedHeaders: ['Location']));

        $response = $this->send($app, $method, $path, ['Origin' => self::ORIGIN]);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(
            [
                'Access-Control-Allow-Origin' => self::ORIGIN,
                'Access-Control-Expose-Headers' => 'Location',
                'Vary' => 'Origin',
            ],
            $this->cors($response),
        );
    }

    #[Test]
    public function vary_keeps_the_accept_of_the_error_handler(): void
    {
        $response = $this->send($this->app(htmlErrors: true), 'GET', '/nope', ['Origin' => self::ORIGIN]);

        $this->assertSame(['Accept', 'Origin'], $response->getHeader('Vary'));
    }

    #[Test]
    public function the_exposed_headers_are_announced_on_the_response_but_not_on_the_preflight(): void
    {
        $app = $this->app(new CorsMiddleware(origins: [self::ORIGIN], exposedHeaders: ['Location', 'X-Total']));

        $response = $this->send($app, 'POST', '/users', ['Origin' => self::ORIGIN]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Location, X-Total', $response->getHeaderLine('Access-Control-Expose-Headers'));
        $this->assertFalse($this->preflight($app)->hasHeader('Access-Control-Expose-Headers'));
        $this->assertFalse(
            $this->send($app, 'POST', '/users', ['Origin' => 'https://evil.example.com'])
                ->hasHeader('Access-Control-Expose-Headers'),
        );
    }

    public static function validOrigins(): array
    {
        return [
            ['https://example.com'],
            ['http://localhost'],
            ['http://127.0.0.1:8000'],
            ['http://[::1]:8000'],
            ['http://my_app:3000'],
            ['https://xn--nxasmq6b.com'],
            ['https://example.com:80'],
            ['capacitor://localhost'],
            ['null'],
        ];
    }

    #[Test]
    #[DataProvider('validOrigins')]
    public function these_origins_are_accepted(string $origin): void
    {
        $app = $this->app(new CorsMiddleware(origins: [$origin]));

        $response = $this->send($app, 'GET', '/ok', ['Origin' => $origin]);

        $this->assertSame($origin, $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public static function invalidOrigins(): array
    {
        return [
            ['https://app.com/', 'no path'],
            ['https://app.com/api', 'no path'],
            ['https://app.com?x=1', 'no path'],
            ['https://app.com#x', 'no path'],
            ['app.com', 'no scheme'],
            ['localhost:5173', 'no scheme'],
            ['', 'no scheme'],
            ['https://user@app.com', 'no user'],
            ['https://*.app.com', 'patterns are not supported'],
            ['HTTPS://app.com', 'lowercase'],
            ['https://App.com', 'lowercase'],
            ['https://app.com:443', 'default port'],
            ['http://app.com:80', 'default port'],
            ['https://app.com:99999', 'out of range'],
            ['https://app.com:', 'not scheme://host'],
            ['https://app.com ', 'not scheme://host'],
            ["https://app.com\n", 'not scheme://host'],
            ['https://', 'not scheme://host'],
            ['https://ñ.com', 'xn--'],
        ];
    }

    #[Test]
    #[DataProvider('invalidOrigins')]
    public function an_origin_that_would_never_match_is_rejected(string $origin, string $reason): void
    {
        try {
            new CorsMiddleware(origins: [self::ORIGIN, $origin]);
            $this->fail('No exception');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString("'{$origin}'", $exception->getMessage());
            $this->assertStringContainsString($reason, $exception->getMessage());
        }
    }

    public static function invalidArguments(): array
    {
        return [
            'no origins' => [['origins' => []], 'at least one origin'],
            'not a string' => [['origins' => [null]], 'must be a string'],
            'star with others' => [['origins' => ['*', self::ORIGIN]], 'other origins'],
            'negative max age' => [['origins' => ['*'], 'maxAge' => -1], 'negative'],
        ];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('invalidArguments')]
    public function invalid_arguments_are_rejected(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new CorsMiddleware(...$arguments);
    }
}
