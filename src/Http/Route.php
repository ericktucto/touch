<?php

namespace Touch\Http;

use League\Route\RouteGroup;

/**
 * Base class to group routes: implement routes() to add them to the group, and pass the instance to
 * `$router->group()`.
 *
 * @api
 */
abstract class Route
{
    abstract protected function routes(RouteGroup $group);
    public function __invoke(RouteGroup $group)
    {
        $this->routes($group);
    }
}
