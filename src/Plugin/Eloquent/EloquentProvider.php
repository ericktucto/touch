<?php

namespace Touch\Plugin\Eloquent;

use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;

use function DI\factory;

/**
 * Eloquent ORM: builds the connections of the `databases` config key and gives the models their connection resolver.
 *
 * @api
 */
final class EloquentProvider extends AbstractServiceProvider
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
                    $capsule->addConnection($connection, (string) $name);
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
        // Gives the Eloquent models their connection resolver. Resolving it here also rejects a malformed
        // `databases` key at startup; drivers and credentials are only checked by Laravel on the first query.
        // Not Manager::bootEloquent(): it would also hand the models whatever event dispatcher the Manager has (the
        // one ClockworkProvider sets with debug on), and model events must not depend on debug.
        Model::setConnectionResolver($container->get(ConnectionResolverInterface::class));
    }
}
