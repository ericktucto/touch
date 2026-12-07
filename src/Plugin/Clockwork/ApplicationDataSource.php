<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\DataSource\DataSourceInterface;
use Clockwork\Request\Request;
use League\Route\Dispatcher;
use League\Route\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use Touch\Http\Router;

/**
 * Sets the controller of the request. Clockwork fills the method and URI of its own request after this source is
 * resolved, so it is also a (pass-through) wrap() middleware that remembers the PSR request being dispatched.
 *
 * @internal
 */
final class ApplicationDataSource implements DataSourceInterface, MiddlewareInterface
{
    private ?ServerRequestInterface $incoming = null;

    public function __construct(protected Router $router) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->incoming = $request;
        return $handler->handle($request);
    }

    #[\Override]
    public function resolve(Request $request): Request
    {
        $controller = $this->getController($request);
        if ($controller !== null) {
            $request->controller = $controller;
        }
        return $request;
    }

    /**
     * Only matched routes have a controller: 404 and 405 responses are recorded too and get none. The route handler
     * is only described, never resolved: resolving it would build the controller, which the request may never have
     * reached (e.g. a middleware answered 403). A failure here must never break the request being profiled.
     */
    protected function getController(Request $request): ?string
    {
        try {
            $strategy = $this->router->getStrategy();
            if ($strategy === null) {
                return null;
            }
            $dispatcher = new Dispatcher($this->router->getRouteData());
            $dispatcher->setStrategy($strategy);

            $method = $this->incoming?->getMethod() ?? (string) $request->method;
            $path = $this->incoming?->getUri()->getPath() ?? parse_url((string) $request->uri, PHP_URL_PATH);
            $match = $dispatcher->dispatch($method, is_string($path) ? $path : '/');
            if ($match[0] !== Dispatcher::FOUND) {
                return null;
            }
            // league/route keeps the handler as it was registered and has no getter for it
            $handler = (new \ReflectionProperty(Route::class, 'handler'))->getValue($match[1]);
            return self::describe($handler);
        } catch (Throwable) {
            return null;
        }
    }

    private static function describe(mixed $handler): ?string
    {
        if ($handler instanceof \Closure) {
            return 'Closure';
        }
        if (is_string($handler) && str_contains($handler, '::')) {
            $handler = explode('::', $handler, 2);
        }
        if (is_array($handler) && count($handler) === 2) {
            [$controller, $method] = array_values($handler);
            $class = is_object($controller) ? $controller::class : $controller;
            return is_string($class) && is_string($method) ? "{$class}@{$method}" : null;
        }
        if (is_object($handler)) {
            return $handler::class;
        }
        // an invokable class name, or a plain function name
        return is_string($handler) ? $handler : null;
    }

    #[\Override]
    public function extend(Request $request): void {}

    #[\Override]
    public function reset(): void
    {
        $this->incoming = null;
    }
}
