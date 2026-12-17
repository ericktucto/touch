<?php

namespace Touch\Tests\Integration\Fixtures\Middlewares;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Passes on a copy of the request with an attribute, as a middleware that authenticates or tags the request does.
 */
class TagMiddleware implements MiddlewareInterface
{
    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        return $handler->handle($request->withAttribute('tag', 'from-middleware'));
    }
}
