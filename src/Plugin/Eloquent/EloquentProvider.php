<?php

namespace Touch\Plugin\Eloquent;

use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;

use function DI\factory;

/** @api */
class EloquentProvider extends AbstractServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Eloquent is a runtime dependency: fail at boot, not on the first query.
        $this->requirePackage(Manager::class, 'illuminate/database');
        $builder->addDefinitions([
            Manager::class => factory(function (ContainerInterface $container): Manager {
                $databases = $container->get('config')->get('databases');
                $config = new DatabaseConfig(is_array($databases) ? $databases : [], $container->get('path'));

                $capsule = new Manager();
                foreach ($config->connections() as $name => $connection) {
                    $capsule->addConnection($connection, $name);
                }
                $capsule->getDatabaseManager()->setDefaultConnection($config->defaultName());
                return $capsule;
            }),
            ConnectionResolverInterface::class => factory(
                fn(ContainerInterface $container): ConnectionResolverInterface => $container
                    ->get(Manager::class)
                    ->getDatabaseManager(),
            ),
        ]);
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        // Gives the Eloquent models their connection resolver. Resolving the Manager here also rejects a malformed
        // `databases` key at startup; drivers and credentials are only checked by Laravel on the first query.
        $container->get(Manager::class)->bootEloquent();
    }
}
