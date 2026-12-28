<?php

namespace Touch\Plugin\Monolog;

use DI\ContainerBuilder;
use Monolog\Level;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;

use function DI\factory;
use function DI\get;

/**
 * Monolog: registers the `Psr\Log\LoggerInterface` that Touch logs to, and `Monolog\Logger`, the same instance, set up
 * with the `logging` config key: `path` (default `php://stderr`), `level` (`debug`), `format` (`line` or `json`) and
 * `channel` (`app`). A `LoggerInterface` of the `definitions` config key replaces it.
 *
 * An unknown option or an invalid value throws InvalidArgumentException when the application is created.
 *
 * @api
 */
final class MonologProvider extends AbstractServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        $this->requirePackage(Logger::class, 'monolog/monolog');
        // Monolog 3: the one before has no Level.
        $this->requirePackage(Level::class, 'monolog/monolog:^3.0');
        $builder->addDefinitions([
            Logger::class => factory([LoggerFactory::class, 'create']),
            LoggerInterface::class => get(Logger::class),
        ]);
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        // Also when the logger of the application replaces this one, which would leave a wrong key unnoticed.
        LoggingConfig::fromContainer($container);
    }
}
