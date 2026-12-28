<?php

namespace Touch\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides the arguments a route is called with, for example to give it a typed object built from the body. Touch uses
 * the one the container has under this interface name (from `definitions` or a service provider).
 *
 * It runs after the middleware of the route, and not for the automatic OPTIONS answer. What it throws goes to the
 * error handler like an error of the route: a ValidationException is a 422, an HTTP exception keeps its status, and
 * anything else is a 500 that is logged.
 *
 * @api
 */
interface ArgumentResolver
{
    /**
     * @param callable $handler the route as Touch calls it: a closure, `[$object, 'method']` or an invokable object
     * @param array<string, string> $args the parameters of the route path, as the route gets them in `$args`
     * @return array<array-key, mixed>|null the arguments, in order or by parameter name (positional ones first), with a
     * value for every required parameter; `[]` calls the route with none, and null as usual, with `($request, $args)`.
     * Arguments the route cannot take (an unknown name, a missing one) are a bug: a 500 that is logged.
     */
    public function resolve(callable $handler, ServerRequestInterface $request, array $args): ?array;
}
