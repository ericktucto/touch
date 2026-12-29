<?php

namespace Touch\Http;

use InvalidArgumentException;
use League\Route\ContainerAwareInterface;
use League\Route\Dispatcher;
use League\Route\Middleware\MiddlewareAwareInterface;
use League\Route\Route as LeagueRoute;
use League\Route\RouteGroup;
use League\Route\Router as LeagueRouter;
use League\Route\Strategy\OptionsHandlerInterface;
use League\Route\Strategy\StrategyInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use Throwable;

/**
 * league/route's router, with wrap() and middleware given as class names or container aliases.
 *
 * @api
 */
final class Router extends LeagueRouter
{
    private const string INVALID = 'Middleware must be a class name, a container alias or an instance of '
        . MiddlewareInterface::class;

    /** @var list<MiddlewareInterface> */
    private array $wrappers = [];

    /**
     * Adds a middleware that wraps the whole dispatch. Unlike middleware(), it runs on every request, also when no
     * route matches (404/405), and outside the error handler, so it sees the final response (500s included).
     * Wrappers run in the order they are added: the first one is the outermost. With $outermost the middleware goes
     * outside the ones already added, for one that has to see what all of them do (a profiler); among those that
     * ask for it, the last one added is the outermost.
     */
    public function wrap(MiddlewareInterface $middleware, bool $outermost = false): static
    {
        if ($outermost) {
            array_unshift($this->wrappers, $middleware);
        } else {
            $this->wrappers[] = $middleware;
        }
        return $this;
    }

    /**
     * The handler of a route as it was defined, without creating its controller, for tools that list the routes. A
     * RequestHandlerInterface instance comes as league/route keeps it: `[$handler, 'handle']`.
     *
     * @return callable|array<array-key, mixed>|string
     */
    public function handlerOf(LeagueRoute $route): callable|array|string
    {
        // league/route keeps it protected, and getCallable() creates the controller through the container. Touch pins
        // the major version of league/route, so the property stays.
        /** @var callable|array<array-key, mixed>|string $handler */
        $handler = (new ReflectionProperty(LeagueRoute::class, 'handler'))->getValue($route);
        return $handler;
    }

    /**
     * league/route resolves middleware given as class names before its throwable handler is on the stack, so an
     * exception thrown while building one (e.g. a constructor that connects to a database) would skip it and reach
     * the client with its message. Those exceptions go through the strategy's throwable handler too, as do the ones
     * thrown by a wrapper: they become a response where they happen, so the wrappers outside it still get one.
     */
    #[Override]
    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $next = fn(ServerRequestInterface $request): ResponseInterface => $this->dispatchRoutes($request);
        foreach (array_reverse($this->wrappers) as $wrapper) {
            $inner = $this->asHandler($next);
            $next = function (ServerRequestInterface $request) use ($wrapper, $inner): ResponseInterface {
                try {
                    return $wrapper->process($request, $inner);
                } catch (Throwable $exception) {
                    return $this->handleThrowable($request, $exception);
                }
            };
        }
        return $next($request);
    }

    /** @param \Closure(ServerRequestInterface): ResponseInterface $next */
    private function asHandler(\Closure $next): RequestHandlerInterface
    {
        return new class ($next) implements RequestHandlerInterface {
            /** @param \Closure(ServerRequestInterface): ResponseInterface $next */
            public function __construct(private readonly \Closure $next) {}

            #[Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->next)($request);
            }
        };
    }

    private function dispatchRoutes(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $rejection = $request->getAttribute(Request::REJECTION);
            if ($rejection instanceof Throwable) {
                throw $rejection;
            }
            $strategy = $this->getStrategy();
            if ($request->getMethod() === 'OPTIONS' && $strategy instanceof OptionsHandlerInterface) {
                $match = $this->match($request);
                if ($match->isMethodNotAllowed()) {
                    return $this->dispatchOptions($request, $strategy, $match->getAllowedMethods());
                }
            }
            return parent::dispatch($request);
        } catch (Throwable $exception) {
            return $this->handleThrowable($request, $exception);
        }
    }

    /**
     * Answers an OPTIONS request that no route of its own answers, with the methods of the routes that meet the path.
     * It goes through the router's middleware, as the routes do, so a CORS middleware sees the preflight requests.
     *
     * @param array<string> $methods
     */
    private function dispatchOptions(
        ServerRequestInterface $request,
        OptionsHandlerInterface&StrategyInterface $strategy,
        array $methods,
    ): ResponseInterface {
        $path = $request->getUri()->getPath();
        $route = new LeagueRoute('OPTIONS', $path, $strategy->getOptionsCallable($methods));
        $dispatcher = new Dispatcher([['OPTIONS' => [$path => $route]], []], $strategy, []);
        foreach ($this->getMiddlewareStack() as $middleware) {
            if (is_string($middleware)) {
                $dispatcher->lazyMiddleware($middleware);
            } else {
                $dispatcher->middleware($middleware);
            }
        }
        return $dispatcher->dispatchRequest($request);
    }

    private function handleThrowable(ServerRequestInterface $request, Throwable $exception): ResponseInterface
    {
        $strategy = $this->getStrategy();
        if ($strategy === null) {
            throw $exception;
        }
        $rethrow = new class ($exception) implements RequestHandlerInterface {
            public function __construct(private readonly Throwable $exception) {}

            #[Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };
        return $strategy->getThrowableHandler()->process($request, $rethrow);
    }

    /**
     * league/route 7.0.0 registers every route, also the ones whose scheme, host or port the request does not meet, so
     * two routes with the same method and path on different hosts throw FastRoute\BadRouteException on every request
     * (league/route 5 only registered the ones the request met). Only those are registered here. The routes are
     * prepared with the first request, as in league/route 5: a process that serves many requests (Swoole,
     * RoadRunner...) only has the routes that the first one meets. Remove it when league/route fixes this.
     */
    #[Override]
    public function prepareRoutes(ServerRequestInterface $request): void
    {
        $this->collectGroupRoutes();
        $all = $this->routes;
        $this->routes = array_values(array_filter(
            $all,
            fn(LeagueRoute $route): bool => $this->meetsConditions($route, $request),
        ));
        try {
            parent::prepareRoutes($request);
        } finally {
            // getRoutes(), getNamedRoute() and generateUrl() keep seeing every route
            $this->routes = $all;
        }
    }

    /** The same comparison as League\Route\Dispatcher::isExtraConditionMatch(): null means any. */
    private function meetsConditions(LeagueRoute $route, ServerRequestInterface $request): bool
    {
        $uri = $request->getUri();
        return ($route->getScheme() === null || $route->getScheme() === $uri->getScheme())
            && ($route->getHost() === null || $route->getHost() === $uri->getHost())
            && ($route->getPort() === null || $route->getPort() === $uri->getPort());
    }

    /**
     * league/route registers an OPTIONS route for each path, and they collide with each other and with your own routes
     * (GET /users/{id} with POST /users/{user}, or options('/x') before get('/x')): FastRoute throws on every request
     * of the application. 7.0.0 also builds them without a strategy, so each one answers 500. They are not registered:
     * dispatchOptions() answers OPTIONS instead.
     *
     * @param array<string, array<string>> $options
     */
    #[Override]
    protected function buildOptionsRoutes(array $options, int $index = 0): void {}

    /**
     * @param MiddlewareInterface|string|array<MiddlewareInterface|string>|null $middleware
     */
    #[Override]
    public function group(
        string $prefix,
        callable $group,
        MiddlewareInterface|array|string|null $middleware = null,
    ): RouteGroup {
        $group = new RouteGroup($prefix, $group, $this);
        if ($middleware !== null) {
            $this->addTo($group, $middleware);
        }
        $this->groups[] = $group;
        return $group;
    }

    /**
     * Class names and container aliases are kept as strings and resolved by the container at dispatch time.
     *
     * @param MiddlewareInterface|string|array<MiddlewareInterface|string> $middleware
     */
    #[Override]
    public function middleware(MiddlewareInterface|array|string $middleware): MiddlewareAwareInterface
    {
        foreach (is_array($middleware) ? $middleware : [$middleware] as $item) {
            $this->assertValid($item);
            $this->middleware[] = $item;
        }
        return $this;
    }

    private function addTo(MiddlewareAwareInterface $target, MiddlewareInterface|array|string $middleware): void
    {
        foreach (is_array($middleware) ? $middleware : [$middleware] as $item) {
            $this->assertValid($item);
            if (is_string($item)) {
                $target->lazyMiddleware($item);
            } else {
                $target->middleware($item);
            }
        }
    }

    /**
     * Fails at registration time instead of on the first request.
     */
    private function assertValid(mixed $item): void
    {
        if ($item instanceof MiddlewareInterface) {
            return;
        }
        if (!is_string($item) || !$this->isMiddlewareName($item)) {
            throw new InvalidArgumentException(
                self::INVALID . ', got ' . (is_string($item) ? "'{$item}'" : get_debug_type($item)),
            );
        }
    }

    /**
     * A class is checked by its type and never as an alias: the container says it has any class it can build. What an
     * alias resolves to is only known when it is built, at dispatch time.
     */
    private function isMiddlewareName(string $name): bool
    {
        if (class_exists($name) || interface_exists($name)) {
            return is_a($name, MiddlewareInterface::class, true);
        }
        $strategy = $this->getStrategy();
        return $strategy instanceof ContainerAwareInterface && $strategy->getContainer()?->has($name) === true;
    }
}
