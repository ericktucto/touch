<?php

namespace Touch\Plugin\Twig;

use Psr\Container\ContainerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Builds the Twig environment with the views folder of the `views` config key. It is a class and not a closure so
 * that PHP-DI can compile the container: it cannot compile a closure that uses `$this`.
 *
 * @internal
 */
final class EnvironmentFactory
{
    /**
     * @param array<string, mixed> $options Options for Twig\Environment.
     */
    public static function create(ContainerInterface $container, array $options): Environment
    {
        return new Environment(new FilesystemLoader(self::viewsPath($container)), $options);
    }

    private static function viewsPath(ContainerInterface $container): string
    {
        $views = $container->get('config')->get('views', 'views');
        if (!is_string($views)) {
            throw new \InvalidArgumentException("Config 'views' must be a string");
        }
        $path = str_starts_with($views, '/') ? $views : "{$container->get('path')}/{$views}";
        return rtrim($path, '/');
    }
}
