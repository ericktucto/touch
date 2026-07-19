<?php

namespace Touch\Core\Contracts;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;

interface ServiceProvider
{
    /** Fase 1: solo aporta definiciones. El contenedor NO existe todavía. */
    public function register(ContainerBuilder $builder): void;

    /** Fase 2: contenedor construido. Aquí van los side effects globales. */
    public function boot(ContainerInterface $container): void;
}
