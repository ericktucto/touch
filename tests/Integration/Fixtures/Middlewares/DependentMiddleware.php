<?php

namespace Touch\Tests\Integration\Fixtures\Middlewares;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Tests\Integration\Fixtures\Definitions\Objects\Foo;

class DependentMiddleware implements MiddlewareInterface
{
    public function __construct(private Foo $foo) {}

    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        $response = $handler->handle($request);
        return $response->withHeader('X-Foo', $this->foo->isFoo() ? 'yes' : 'no');
    }
}
