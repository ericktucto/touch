<?php

namespace Touch\Plugin\Whoops;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Http\DebugErrorPage;
use Whoops\Run;

use function DI\autowire;
use function DI\factory;

/**
 * Whoops error pages, also for the 500s of the routes, with the passwords hidden. It only activates when the `debug`
 * config key is true; then PHP warnings and notices are exceptions, but deprecations are not.
 *
 * @api
 */
final class WhoopsProvider extends AbstractServiceProvider
{
    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Lazy definitions: nothing from filp/whoops is loaded until boot() runs with debug on, or a page is drawn.
        $builder->addDefinitions([
            Run::class => factory(function (): Run {
                $run = new Run(new DeprecationSkippingSystem());
                $run->pushHandler(new PasswordHidingPageHandler());
                return $run;
            }),
            DebugErrorPage::class => autowire(WhoopsErrorPage::class),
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
