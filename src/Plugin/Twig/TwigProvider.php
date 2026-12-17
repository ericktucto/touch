<?php

namespace Touch\Plugin\Twig;

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Touch\Core\Contracts\AbstractServiceProvider;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

use function DI\factory;

/**
 * Twig: registers `Twig\Environment` with the views folder of the `views` config key.
 *
 * @api
 */
final class TwigProvider extends AbstractServiceProvider
{
    /**
     * @param array<string, mixed> $options Options for Twig\Environment (cache, debug, strict_variables...).
     */
    public function __construct(private readonly array $options = []) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Twig is a runtime dependency: fail at boot, not on the first render.
        $this->requirePackage(Environment::class, 'twig/twig');
        $builder->addDefinitions([
            Environment::class => factory(
                fn(ContainerInterface $container): Environment => new Environment(
                    new FilesystemLoader($this->viewsPath($container)),
                    $this->options,
                ),
            ),
        ]);
    }

    private function viewsPath(ContainerInterface $container): string
    {
        $views = $container->get('config')->get('views', 'views');
        if (!is_string($views)) {
            throw new \InvalidArgumentException("Config 'views' must be a string");
        }
        $path = str_starts_with($views, '/') ? $views : "{$container->get('path')}/{$views}";
        return rtrim($path, '/');
    }
}
