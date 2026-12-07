<?php

use Clockwork\Support\Vanilla\Clockwork;
use Http\Factory\Guzzle\ResponseFactory;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Touch\Core\Clockwork\Laravel\Dispatcher as ClockworkDispatcher;
use Touch\Core\Factories\{
    Clockwork as ClockworkFactory,
    EloquentConnection as EloquentConnectionFactory,
    EngineTemplate as EngineTemplateFactory,
    Router as RouterFactory,
    ServerRequest as ServerRequestFactory,
    Twig as TwigFactory,
    TouchStrategy as TouchStrategyFactory,
};
use Touch\Http\EngineTemplate;
use Touch\Http\Router;
use Touch\Http\TouchStrategy;

use function DI\autowire;
use function DI\factory;

return [
    ResponseFactoryInterface::class => fn() => new ResponseFactory(),
    Router::class => factory([RouterFactory::class, "create"]),
    TouchStrategy::class => factory([TouchStrategyFactory::class, "create"]),
    ServerRequestInterface::class => factory([ServerRequestFactory::class, "create"]),
    // @todo DEPENDECIES TO PLUGINS:
    ConnectionResolverInterface::class => factory([
        EloquentConnectionFactory::class,
        "create",
    ]),
    DispatcherContract::class => autowire(ClockworkDispatcher::class),
    Clockwork::class => factory([ClockworkFactory::class, "create"]),
    EngineTemplate::class => factory([EngineTemplateFactory::class, "create"]),
    "twig" => factory([TwigFactory::class, "create"]),
    "root" => fn() => __DIR__,
];
