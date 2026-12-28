<?php

namespace Touch\Http;

use League\Route\Http\Exception\MethodNotAllowedException;
use League\Route\Http\Exception\NotFoundException;
use League\Route\Route;
use League\Route\Strategy\JsonStrategy;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Touch\Log\ErrorLogLogger;

/**
 * league/route's JSON strategy with the errors of Touch (problem+json, or HTML with an HtmlErrorRenderer; 404 and 405
 * included). With debug, a DebugErrorPage draws the 500s for a client that prefers HTML. With an ArgumentResolver, it
 * decides the arguments of the routes.
 *
 * The `$debugErrorPage` parameter of the constructor takes an `@internal` type: it is there for the plugins of Touch.
 *
 * @api
 */
final class TouchStrategy extends JsonStrategy
{
    private LoggerInterface $logger;

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private bool $debug = false,
        int $jsonFlags = 0,
        ?LoggerInterface $logger = null,
        private readonly ?HtmlErrorRenderer $htmlErrorRenderer = null,
        private readonly ?DebugErrorPage $debugErrorPage = null,
        private readonly ?ArgumentResolver $argumentResolver = null,
    ) {
        parent::__construct($responseFactory, $jsonFlags);
        // In place of the one of JsonStrategy, which gives a Content-Type also to the responses without a body.
        $this->responseDecorators = [self::defaultContentType(...)];
        $this->logger = $logger ?? new ErrorLogLogger();
    }

    private static function defaultContentType(ResponseInterface $response): ResponseInterface
    {
        $status = $response->getStatusCode();
        $empty = $status === 204 || ($status === 201 && $response->getBody()->getSize() === 0);

        return $empty || $response->hasHeader('content-type')
            ? $response
            : $response->withHeader('content-type', 'application/json');
    }

    #[\Override]
    public function getThrowableHandler(): MiddlewareInterface
    {
        return new ThrowableHandler(
            $this->responseFactory,
            $this->debug,
            $this->logger,
            $this->htmlErrorRenderer,
            $this->debugErrorPage,
        );
    }

    /**
     * As JsonStrategy's, except that the ArgumentResolver can choose the arguments of the route.
     */
    #[\Override]
    public function invokeRouteCallable(Route $route, ServerRequestInterface $request): ResponseInterface
    {
        $handler = $route->getCallable($this->getContainer());
        $response = $handler(...$this->arguments($handler, $request, $route->getVars()));

        // The same as in league/route 7's JsonStrategy::invokeRouteCallable(), which calls the route itself.
        if ($this->isJsonSerializable($response)) {
            $body = json_encode($response, $this->jsonFlags);
            $response = $this->responseFactory->createResponse();
            if (is_string($body)) {
                $response->getBody()->write($body);
            }
        }

        return $this->decorateResponse($response);
    }

    /**
     * @param array<string, string> $args
     * @return array<array-key, mixed>
     */
    private function arguments(callable $handler, ServerRequestInterface $request, array $args): array
    {
        $resolved = $handler instanceof AutomaticOptions
            ? null
            : $this->argumentResolver?->resolve($handler, $request, $args);

        return $resolved ?? [$request, $args];
    }

    /**
     * Throws instead of building the response, so ThrowableHandler is the only place that formats errors.
     */
    #[\Override]
    public function getNotFoundDecorator(NotFoundException $exception): MiddlewareInterface
    {
        return self::throwThrowableMiddleware($exception);
    }

    #[\Override]
    public function getMethodNotAllowedDecorator(MethodNotAllowedException $exception): MiddlewareInterface
    {
        return self::throwThrowableMiddleware(
            new MethodNotAllowedException(self::allowed($exception->getAllowedMethods())),
        );
    }

    private static function throwThrowableMiddleware(Throwable $error): MiddlewareInterface
    {
        return new class ($error) implements MiddlewareInterface {
            public function __construct(private readonly Throwable $error) {}

            #[\Override]
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                throw $this->error;
            }
        };
    }

    #[\Override]
    public function getOptionsCallable(array $methods): callable
    {
        $answer = parent::getOptionsCallable(self::allowed($methods));

        return new AutomaticOptions($answer(...));
    }

    /**
     * The Allow header lists every method the path supports (RFC 9110, section 10.2.1). league/route leaves out HEAD,
     * which FastRoute answers with the GET route, and OPTIONS in the OPTIONS response it generates. It repeats a method
     * when several routes meet the path (GET /users/me and GET /users/{id}).
     *
     * @param array<array-key, string> $methods
     * @return list<string>
     */
    private static function allowed(array $methods): array
    {
        $allowed = [];
        foreach (array_unique($methods) as $method) {
            $allowed[] = $method;
            if ($method === 'GET' && !in_array('HEAD', $methods, true)) {
                $allowed[] = 'HEAD';
            }
        }
        if (!in_array('OPTIONS', $allowed, true)) {
            $allowed[] = 'OPTIONS';
        }
        return $allowed;
    }
}
