<?php

namespace Touch\Http;

use InvalidArgumentException;
use League\Route\ContainerAwareInterface;
use League\Route\Middleware\MiddlewareAwareInterface;
use League\Route\RouteGroup;
use League\Route\Router as LeagueRouter;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/** @api */
class Router extends LeagueRouter
{
    private const string INVALID = 'Middleware must be a class name, a container alias or an instance of '
        . MiddlewareInterface::class;

    public function getRouteData(): array
    {
        return $this->routeCollector->getData();
    }

    /** @var list<MiddlewareInterface> */
    private array $wrappers = [];

    /**
     * Adds a middleware that wraps the whole dispatch. Unlike middleware(), it runs on every request, also when no
     * route matches (404/405), and outside the error handler, so it sees the final response (500s included).
     * Wrappers run in the order they are added: the first one is the outermost.
     */
    public function wrap(MiddlewareInterface $middleware): static
    {
        $this->wrappers[] = $middleware;
        return $this;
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
            return parent::dispatch($request);
        } catch (Throwable $exception) {
            return $this->handleThrowable($request, $exception);
        }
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
