<?php

namespace Touch\Core\Factories;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Touch\Http\ArgumentResolver;
use Touch\Http\DebugErrorPage;
use Touch\Http\HtmlErrorRenderer;
use Touch\Http\TouchStrategy as Strategy;

/**
 * Builds the Touch strategy: debug from the config, and the PSR-3 logger, the HtmlErrorRenderer, the ArgumentResolver
 * and, only with debug, the DebugErrorPage of the container, if there are any.
 *
 * @internal
 */
final class TouchStrategy
{
    public static function create(ContainerInterface $container): Strategy
    {
        $debug = $container->get('config')->get('debug') === true;
        $strategy = new Strategy(
            $container->get(ResponseFactoryInterface::class),
            $debug,
            logger: $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
            htmlErrorRenderer: $container->has(HtmlErrorRenderer::class)
                ? $container->get(HtmlErrorRenderer::class)
                : null,
            // Not asked for without debug: a plugin may define it with a package that is not installed in production.
            debugErrorPage: $debug && $container->has(DebugErrorPage::class)
                ? $container->get(DebugErrorPage::class)
                : null,
            argumentResolver: $container->has(ArgumentResolver::class)
                ? $container->get(ArgumentResolver::class)
                : null,
        );
        $strategy->setContainer($container);
        return $strategy;
    }
}
