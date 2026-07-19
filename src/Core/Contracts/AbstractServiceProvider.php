<?php

namespace Touch\Core\Contracts;

abstract class AbstractServiceProvider implements ServiceProvider
{
    public function register(ContainerBuilder $builder): void {}
    public function boot(ContainerInterface $container): void {}
}
