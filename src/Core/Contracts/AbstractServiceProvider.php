<?php

namespace Touch\Core\Contracts;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Exceptions\MissingPackageException;

abstract class AbstractServiceProvider implements ServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void {}
    #[\Override]
    public function boot(ContainerInterface $container): void {}

    /**
     * Fails fast when an optional package needed by this provider is not installed.
     *
     * @throws MissingPackageException
     */
    protected function requirePackage(string $class, string $package): void
    {
        if (class_exists($class) || interface_exists($class)) {
            return;
        }
        throw new MissingPackageException(
            sprintf('%s requires %s. Install it with: composer require %s', static::class, $package, $package),
        );
    }
}
