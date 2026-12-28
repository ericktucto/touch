<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use League\Route\RouteGroup;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Application;
use Touch\Http\Response;
use Touch\Http\Route;

/**
 * The URLs of the named routes, with league/route's generateUrl() and the router of Touch.
 */
class RouteUrlTest extends TestCase
{
    private function newApp(): Application
    {
        $app = Application::create($this->quietKernel(__DIR__ . '/Fixtures/config.prod.yml'));
        $app->route()->get('/users/{id:number}', fn() => [])->setName('users.show');
        $app->route()->group('/admin', function (RouteGroup $group): void {
            $group->get('/users/{id}[/{tab}]', fn() => [])->setName('admin.user');
        });
        $app->route()->group('/shop', new class extends Route {
            protected function routes(RouteGroup $group)
            {
                $group->get('/items/{item}', fn() => [])->setName('shop.item');
            }
        });

        return $app;
    }

    #[Test]
    public function a_named_route_gives_its_url(): void
    {
        $this->assertSame('/users/5', $this->newApp()->route()->generateUrl('users.show', ['id' => '5']));
    }

    #[Test]
    public function the_parameters_that_are_not_in_the_path_go_to_the_query(): void
    {
        $url = $this->newApp()->route()->generateUrl('users.show', ['id' => '5', 'page' => '2', 'q' => 'a b&c']);

        $this->assertSame('/users/5?page=2&q=a+b%26c', $url);
    }

    #[Test]
    public function a_parameter_that_is_missing_throws(): void
    {
        $app = $this->newApp();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('{id:number}');

        $app->route()->generateUrl('users.show');
    }

    #[Test]
    public function groups_and_route_classes_add_their_prefix(): void
    {
        $router = $this->newApp()->route();

        $this->assertSame('/admin/users/7', $router->generateUrl('admin.user', ['id' => '7']));
        $this->assertSame('/admin/users/7/posts', $router->generateUrl('admin.user', ['id' => '7', 'tab' => 'posts']));
        $this->assertSame('/shop/items/pen', $router->generateUrl('shop.item', ['item' => 'pen']));
    }

    #[Test]
    public function every_named_route_keeps_its_url_after_a_request_also_the_ones_of_other_hosts(): void
    {
        $app = $this->newApp();
        $app->route()->get('/a', fn() => [])->setHost('a.example.com')->setName('a');
        $app->route()->get('/b', fn() => [])->setHost('b.example.com')->setName('b');
        $app->route()->get('/last', fn() => Response::json([
            'a' => $app->route()->generateUrl('a'),
            'b' => $app->route()->generateUrl('b'),
            'user' => $app->route()->generateUrl('users.show', ['id' => '1']),
            'admin' => $app->route()->generateUrl('admin.user', ['id' => '2']),
            'item' => $app->route()->generateUrl('shop.item', ['item' => 'x']),
        ]))->setName('last');

        $response = $app->handle(new ServerRequest('GET', 'http://b.example.com/last'));

        $this->assertSame(
            '{"a":"\/a","b":"\/b","user":"\/users\/1","admin":"\/admin\/users\/2","item":"\/shop\/items\/x"}',
            (string) $response->getBody(),
        );
        $this->assertSame('/b', $app->route()->generateUrl('b'));
        $this->assertSame('/last', $app->route()->generateUrl('last'));
    }

    /** The way the README builds an absolute URL. */
    #[Test]
    public function an_absolute_url_takes_the_origin_of_the_request(): void
    {
        $app = $this->newApp();
        $app->route()->get('/link', function (ServerRequestInterface $request) use ($app) {
            $path = $app->route()->generateUrl('users.show', ['id' => '5', 'ref' => 'mail']);

            return ['url' => (string) UriResolver::resolve($request->getUri(), new Uri($path))];
        });

        $response = $app->handle(new ServerRequest('GET', 'https://api.example.com:8443/link?page=3'));

        $this->assertSame(
            ['url' => 'https://api.example.com:8443/users/5?ref=mail'],
            json_decode((string) $response->getBody(), true),
        );
    }
}
