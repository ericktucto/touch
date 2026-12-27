<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\DataSource\DataSourceInterface;
use Clockwork\DataSource\EloquentDataSource;
use Clockwork\Storage\StorageInterface;
use Clockwork\Support\Vanilla\Clockwork;
use DI\Container;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Http\Router;
use Touch\Plugin\Session\SessionReporter;
use Twig\Environment;

use function DI\factory;

/**
 * Clockwork debugger. It only activates when the `debug` config key is true and, like Whoops, can be registered
 * always: without debug nothing from itsgoingd/clockwork is loaded.
 *
 * It hooks into the router with Router::wrap(), so 404, 405 and 500 responses are recorded too. It wraps outside
 * the other plugins, in any registration order, so it also sees what they do, such as the 500 of a session that
 * could not be saved.
 *
 * Twig views and Eloquent queries are collected only if TwigProvider / EloquentProvider are registered (and, for
 * queries, illuminate/events is installed), in any registration order. The sessions too if SessionProvider is, also
 * in any order: the session data of each request at its end, and a tab with its state, changes, flash messages and
 * forms. With Clockwork disabled (the `enable` option), the sessions plugin is not asked for them.
 *
 * @api
 */
final class ClockworkProvider extends AbstractServiceProvider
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
            Clockwork::class => factory([ClockworkFactory::class, 'create'])->parameter('options', $this->options),
        ]);
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        if ($container->get('config')->get('debug') !== true) {
            return;
        }
        // Checked here, not in register(): itsgoingd/clockwork is usually a dev dependency, missing in production.
        $this->requirePackage(Clockwork::class, 'itsgoingd/clockwork', dev: true);

        /** @var Clockwork $clockwork */
        $clockwork = $container->get(Clockwork::class);
        $this->hidePasswords($clockwork);
        /** @var Router $router */
        $router = $container->get(Router::class);
        /** @var ResponseFactoryInterface $responses */
        $responses = $container->get(ResponseFactoryInterface::class);
        $router->wrap((new Middleware($clockwork))->withResponseFactory($responses), outermost: true);

        $application = new ApplicationDataSource($router);
        $router->wrap($application);
        $this->addDataSource($clockwork, $application);

        $known = $container instanceof Container ? $container->getKnownEntryNames() : [];
        if (in_array(Environment::class, $known, true)) {
            $this->hookTwig($clockwork, $container);
        }
        if (in_array(Manager::class, $known, true)) {
            $this->hookEloquent($clockwork, $container);
        }
        if (in_array(SessionReporter::class, $known, true) && $this->collects($clockwork)) {
            $this->hookSessions($clockwork, $router, $container);
        }
    }

    /**
     * The vanilla wrapper forwards addDataSource() to Clockwork's own instance through __call(), which static analysis
     * cannot see, and getClockwork() has no return type: the type is stated here so the call is still checked.
     */
    private function addDataSource(Clockwork $clockwork, DataSourceInterface $source): void
    {
        /** @var \Clockwork\Clockwork $inner */
        $inner = $clockwork->getClockwork();
        $inner->addDataSource($source);
    }

    /** Wraps the storage Clockwork made from its config, whatever it is: nothing is saved without going through it. */
    private function hidePasswords(Clockwork $clockwork): void
    {
        /** @var \Clockwork\Clockwork $inner */
        $inner = $clockwork->getClockwork();
        /** @var StorageInterface $storage */
        $storage = $inner->getStorage();
        $inner->setStorage(new PasswordHidingStorage($storage));
    }

    /**
     * False if Clockwork will not resolve any request. It reads the config and not isEnabled(), which with `enable`
     * null depends on each request, and at boot would keep the one of the globals as the request of Clockwork.
     */
    private function collects(Clockwork $clockwork): bool
    {
        /** @var array<string, mixed> $config */
        $config = $clockwork->getConfig();

        return $config['enable'] === null || $config['enable'] || $config['collect_data_always'];
    }

    private function hookSessions(Clockwork $clockwork, Router $router, ContainerInterface $container): void
    {
        /** @var SessionReporter $reporter */
        $reporter = $container->get(SessionReporter::class);
        $source = new SessionDataSource();
        $reporter->listen($source->record(...));
        // Outside Clockwork's own middleware, so every request it can record starts without the previous report.
        $router->wrap($source, outermost: true);
        $this->addDataSource($clockwork, $source);
    }

    private function hookTwig(Clockwork $clockwork, ContainerInterface $container): void
    {
        /** @var Environment $twig */
        $twig = $container->get(Environment::class);
        $source = new TwigDataSource($twig);
        $source->listenToEvents();
        $this->addDataSource($clockwork, $source);
    }

    private function hookEloquent(Clockwork $clockwork, ContainerInterface $container): void
    {
        // Needed to listen to the queries; illuminate/database does not install it.
        $this->requirePackage(Dispatcher::class, 'illuminate/events', dev: true);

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
        $this->addDataSource($clockwork, $source);
    }
}
