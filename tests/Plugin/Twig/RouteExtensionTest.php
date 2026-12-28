<?php

namespace Touch\Tests\Plugin\Twig;

use GuzzleHttp\Psr7\ServerRequest;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Application;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Kernel;
use Touch\Plugin\Session\SessionProvider;
use Touch\Plugin\Twig\TwigProvider;
use Twig\Environment;
use Twig\Error\RuntimeError;

class RouteExtensionTest extends TestCase
{
    private function app(ServiceProvider ...$providers): Application
    {
        $kernel = new Kernel(__DIR__ . '/../Fixtures/production.yml');
        $kernel->addProvider(...($providers ?: [new TwigProvider()]));
        $app = Application::create($kernel);
        $app->route()->get('/users/{id}', fn() => [])->setName('users.show');
        $app->route()->get('/files/{file:.+}', fn() => [])->setName('files');
        $app->route()->get('/{page:.+\.html}', fn() => [])->setName('page');
        $app->route()->group('/admin', function (RouteGroup $group): void {
            $group->get('/', fn() => [])->setName('admin');
        });

        return $app;
    }

    private function render(Application $app, string $template): string
    {
        $twig = $app->getContainer()->get(Environment::class);
        $this->assertInstanceOf(Environment::class, $twig);

        return $twig->createTemplate($template)->render();
    }

    /** @return array<string, array{string, string}> */
    public static function paths(): array
    {
        return [
            'a parameter' => ["{{ path('users.show', {id: 5}) }}", '/users/5'],
            'without parameters' => ["{{ path('admin') }}", '/admin'],
            'the query, escaped for HTML' => [
                "{{ path('users.show', {id: 5, a: 1, b: 'x y'}) }}",
                '/users/5?a=1&amp;b=x+y',
            ],
            'what would change the URL' => [
                "{{ path('users.show', {id: 'a/b?c#d e%'}) }}",
                '/users/a%2Fb%3Fc%23d%20e%25',
            ],
            'quotes' => ["{{ path('users.show', {id: '\"><x'}) }}", '/users/%22%3E%3Cx'],
            'a pattern with slashes' => [
                "{{ path('files', {file: 'docs/a b.pdf'}) }}",
                '/files/docs/a%20b.pdf',
            ],
            'no link to another site' => [
                "{{ path('page', {page: '/evil.example/a.html'}) }}",
                '/%2Fevil.example/a.html',
            ],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function path_gives_the_url_of_a_named_route(string $template, string $expected): void
    {
        $this->assertSame($expected, $this->render($this->app(), $template));
    }

    #[Test]
    public function path_works_next_to_the_form_functions_in_any_order(): void
    {
        foreach ([[new TwigProvider(), new SessionProvider()], [new SessionProvider(), new TwigProvider()]] as $order) {
            $app = $this->app(...$order);
            $twig = $app->getContainer()->get(Environment::class);

            $this->assertInstanceOf(Environment::class, $twig);
            $this->assertNotNull($twig->getFunction('path'));
            $this->assertNotNull($twig->getFunction('csrf_field'));
        }
    }

    #[Test]
    public function the_current_route_keeps_its_parameters_as_they_are_in_the_url(): void
    {
        $app = $this->app();
        $app->route()->get('/posts/{id}', function () use ($app) {
            return ['path' => $this->render($app, "{{ path('posts') }}")];
        })->setName('posts');

        $response = $app->handle(new ServerRequest('GET', '/posts/a%20b'));

        $this->assertSame(['path' => '/posts/a%20b'], json_decode((string) $response->getBody(), true));
    }

    /** @return array<string, array{string}> */
    public static function wrong(): array
    {
        return [
            'an unknown name' => ["{{ path('nope') }}"],
            'a missing parameter' => ["{{ path('users.show') }}"],
            'a null parameter' => ["{{ path('users.show', {id: null}) }}"],
            'a list' => ["{{ path('users.show', {id: [1]}) }}"],
        ];
    }

    #[Test]
    #[DataProvider('wrong')]
    public function a_wrong_call_fails(string $template): void
    {
        $app = $this->app();

        $this->expectException(RuntimeError::class);

        $this->render($app, $template);
    }
}
