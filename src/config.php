<?php

use Http\Factory\Guzzle\ResponseFactory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Core\Factories\{
    Router as RouterFactory,
    ServerRequest as ServerRequestFactory,
    TouchStrategy as TouchStrategyFactory,
};
use Touch\Http\Router;
use Touch\Http\TouchStrategy;

use function DI\factory;

return [
    ResponseFactoryInterface::class => fn() => new ResponseFactory(),
    Router::class => factory([RouterFactory::class, "create"]),
    TouchStrategy::class => factory([TouchStrategyFactory::class, "create"]),
    ServerRequestInterface::class => factory([ServerRequestFactory::class, "create"]),
    "root" => fn() => __DIR__,
];
