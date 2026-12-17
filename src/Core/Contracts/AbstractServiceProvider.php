<?php

namespace Touch\Core\Contracts;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Exceptions\MissingPackageException;

/**
 * Base class for service providers: empty register() and boot(), and requirePackage() for optional packages.
 *
 * @api
 */
abstract class AbstractServiceProvider implements ServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void {}
    #[\Override]
    public function boot(ContainerInterface $container): void {}

    /**
     * Fails fast when an optional package needed by this provider is not installed.
     *
     * @param string $class   A class or interface of the package
     * @param bool   $dev     Suggest `composer require --dev` (for development tools such as Whoops or Clockwork)
     * @throws MissingPackageException
     */
    protected function requirePackage(string $class, string $package, bool $dev = false): void
    {
        if (class_exists($class) || interface_exists($class)) {
            return;
        }
        $command = $dev ? "composer require --dev {$package}" : "composer require {$package}";
        throw new MissingPackageException(
            sprintf('%s requires %s. Install it with: %s', static::class, $package, $command),
        );
    }
}
