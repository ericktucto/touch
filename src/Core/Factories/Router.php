<?php

namespace Touch\Core\Factories;

use Psr\Container\ContainerInterface;
use Touch\Http\Router as HttpRouter;
use Touch\Http\TouchStrategy;

/**
 * Builds the router with the Touch strategy.
 *
 * @internal
 */
final class Router
{
    public static function create(
        TouchStrategy $strategy,
        ContainerInterface $container,
    ): HttpRouter {
        $strategy->setContainer($container);
        $router = new HttpRouter();
        $router->setStrategy($strategy);
        return $router;
    }
}
