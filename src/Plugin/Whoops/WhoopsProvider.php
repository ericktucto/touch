<?php

namespace Touch\Plugin\Whoops;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

use function DI\factory;

/**
 * Whoops error pages. It only activates when the `debug` config key is true.
 *
 * @api
 */
final class WhoopsProvider extends AbstractServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Lazy definition: nothing from filp/whoops is loaded until boot() runs with debug on.
        $builder->addDefinitions([
            Run::class => factory(function (): Run {
                $run = new Run();
                $run->pushHandler(new PrettyPageHandler());
                return $run;
            }),
        ]);
    }

    #[\Override]
    public function boot(ContainerInterface $container): void
    {
        if ($container->get('config')->get('debug') !== true) {
            return;
        }
        // Checked here, not in register(): filp/whoops is usually a dev dependency, missing in production.
        $this->requirePackage(Run::class, 'filp/whoops', dev: true);
        $container->get(Run::class)->register();
    }
}
