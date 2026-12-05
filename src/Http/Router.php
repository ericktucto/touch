<?php

namespace Touch\Http;

use InvalidArgumentException;
use League\Route\Middleware\MiddlewareAwareInterface;
use League\Route\RouteGroup;
use League\Route\Router as LeagueRouter;
use Override;
use Psr\Http\Server\MiddlewareInterface;

class Router extends LeagueRouter
{
    private const INVALID = 'Middleware must be a class name or an instance of ' . MiddlewareInterface::class;

    public function getRouteData(): array
    {
        return $this->routeCollector->getData();
    }

    /**
     * @param MiddlewareInterface|class-string|array<MiddlewareInterface|class-string>|null $middleware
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
     * Class names are kept as strings and resolved by the container at dispatch time.
     *
     * @param MiddlewareInterface|class-string|array<MiddlewareInterface|class-string> $middleware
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
     * Only class names are accepted (not container aliases).
     */
    private function assertValid(mixed $item): void
    {
        if ($item instanceof MiddlewareInterface) {
            return;
        }
        if (!is_string($item) || !is_a($item, MiddlewareInterface::class, true)) {
            throw new InvalidArgumentException(self::INVALID);
        }
    }
}
