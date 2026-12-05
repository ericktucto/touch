<?php

namespace Touch\Tests\Integration\Fixtures\Middlewares;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Records the order in which middleware run in a static log.
 */
abstract class TraceMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    public static array $log = [];

    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        self::$log[] = static::class;
        return $handler->handle($request);
    }
}
