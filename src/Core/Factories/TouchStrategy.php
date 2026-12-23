<?php

namespace Touch\Core\Factories;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\TouchStrategy as Strategy;

/**
 * Builds the Touch strategy: debug from the config, and the PSR-3 logger and the HtmlErrorRenderer of the container, if
 * there are any.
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
            htmlErrorRenderer: $container->has(HtmlErrorRenderer::class)
                ? $container->get(HtmlErrorRenderer::class)
                : null,
        );
        $strategy->setContainer($container);
        return $strategy;
    }
}
