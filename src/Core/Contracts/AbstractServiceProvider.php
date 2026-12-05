<?php

namespace Touch\Core\Contracts;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;

abstract class AbstractServiceProvider implements ServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void {}
    #[\Override]
    public function boot(ContainerInterface $container): void {}
}
