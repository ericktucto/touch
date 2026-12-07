<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\DataSource\EloquentDataSource;
use Clockwork\Support\Vanilla\Clockwork;
use DI\Container;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Exceptions\MissingPackageException;
use Touch\Http\Router;
use Twig\Environment;

use function DI\factory;

/**
 * Clockwork debugger. It only activates when the `debug` config key is true and, like Whoops, can be registered
 * always: without debug nothing from itsgoingd/clockwork is loaded.
 *
 * It hooks into the router with Router::wrap(), so 404, 405 and 500 responses are recorded too. Twig views and
 * Eloquent queries are collected only if TwigProvider / EloquentProvider are registered (and, for queries,
 * illuminate/events is installed), in any registration order.
 *
 * @api
 */
class ClockworkProvider extends AbstractServiceProvider
{
    /**
     * @param array<string, mixed> $options Clockwork vanilla options (see
     *        vendor/itsgoingd/clockwork/Clockwork/Support/Vanilla/config.php, e.g. `storage_files_path`, where the
     *        collected requests are saved; by default `<project>/clockwork` next to `vendor/`). They are merged
     *        (shallow, so a `web` key replaces the whole `web` default) over Touch's own:
     *        `['enable' => true, 'register_helpers' => true, 'web' => ['enable' => '/clockwork', 'path' => false]]`.
     */
    public function __construct(private readonly array $options = []) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Lazy definition: nothing from itsgoingd/clockwork is loaded until boot() runs with debug on.
        $builder->addDefinitions([
            Clockwork::class => factory(fn(): Clockwork => Clockwork::init(array_merge([
                'enable' => true,
                'register_helpers' => true,
                'web' => ['enable' => '/clockwork', 'path' => false],
            ], $this->options))),
        ]);
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        if ($container->get('config')->get('debug') !== true) {
            return;
        }
        // Checked here, not in register(): itsgoingd/clockwork is usually a dev dependency, missing in production.
        $this->requirePackage(Clockwork::class, 'itsgoingd/clockwork');

        /** @var Clockwork $clockwork */
        $clockwork = $container->get(Clockwork::class);
        /** @var Router $router */
        $router = $container->get(Router::class);
        /** @var ResponseFactoryInterface $responses */
        $responses = $container->get(ResponseFactoryInterface::class);
        $router->wrap((new Middleware($clockwork))->withResponseFactory($responses));

        $application = new ApplicationDataSource($router);
        $router->wrap($application);
        $clockwork->addDataSource($application);

        $known = $container instanceof Container ? $container->getKnownEntryNames() : [];
        if (in_array(Environment::class, $known, true)) {
            $this->hookTwig($clockwork, $container);
        }
        if (in_array(Manager::class, $known, true)) {
            $this->hookEloquent($clockwork, $container);
        }
    }

    private function hookTwig(Clockwork $clockwork, ContainerInterface $container): void
    {
        /** @var Environment $twig */
        $twig = $container->get(Environment::class);
        $source = new TwigDataSource($twig);
        $source->listenToEvents();
        $clockwork->addDataSource($source);
    }

    private function hookEloquent(Clockwork $clockwork, ContainerInterface $container): void
    {
        if (!class_exists(Dispatcher::class)) {
            throw new MissingPackageException(
                static::class . ' requires illuminate/events to see the Eloquent queries. '
                . 'Install it with: composer require --dev illuminate/events',
            );
        }

        /** @var Manager $manager */
        $manager = $container->get(Manager::class);

        // Model events stay as the user configured them: if Clockwork turned them on only with debug, observers
        // would work in development and not in production.
        $modelDispatcher = Model::getEventDispatcher();
        $dispatcher = $modelDispatcher ?? new Dispatcher();

        $manager->setEventDispatcher($dispatcher);
        foreach ($manager->getDatabaseManager()->getConnections() as $connection) {
            $connection->setEventDispatcher($dispatcher);
        }

        $source = new EloquentDataSource(
            $manager->getDatabaseManager(),
            $dispatcher,
            collectModelsActions: $modelDispatcher !== null,
        );
        $source->listenToEvents();
        $clockwork->addDataSource($source);
    }
}
