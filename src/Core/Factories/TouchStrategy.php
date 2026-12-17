<?php

namespace Touch\Core\Factories;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Touch\Http\TouchStrategy as Strategy;

/**
 * Builds the Touch strategy: debug from the config and the PSR-3 logger of the container, if there is one.
 *
 * @internal
 */
final class TouchStrategy
{
    public static function create(ContainerInterface $container): Strategy
    {
        $strategy = new Strategy(
            $container->get(ResponseFactoryInterface::class),
            $container->get('config')->get('debug') === true,
            logger: $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
        );
        $strategy->setContainer($container);
        return $strategy;
    }
}
