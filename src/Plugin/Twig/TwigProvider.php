<?php

namespace Touch\Plugin\Twig;

use DI\ContainerBuilder;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Contracts\CachingProvider;
use Touch\Http\HtmlErrorRenderer;
use Twig\Environment;

use function DI\add;
use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * Twig: registers `Twig\Environment` with the views folder of the `views` config key and the `path()` function for the
 * URLs of the named routes and, with `errorPages`, the HtmlErrorRenderer that answers the errors as HTML pages to the
 * clients that prefer HTML.
 *
 * @api
 */
final class TwigProvider extends AbstractServiceProvider implements CachingProvider
{
    /**
     * Container entry with the Twig extensions that the plugins of Touch give to the environment, added to it with
     * `DI\add()`. It is for those plugins only and can change.
     *
     * @internal
     */
    public const string EXTENSIONS = 'touch.twig.extensions';

    /**
     * @param array<string, mixed> $options Options for Twig\Environment (cache, debug, strict_variables...). Give a
     * `cache` folder as an absolute path (see CachingProvider).
     * @param bool $errorPages Draw the errors with `errors/<status>.twig`, `errors/error.twig` or, without them, a
     * template of Touch.
     */
    public function __construct(
        private readonly array $options = [],
        private readonly bool $errorPages = false,
    ) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        // Twig is a runtime dependency: fail at boot, not on the first render.
        $this->requirePackage(Environment::class, 'twig/twig');
        $builder->addDefinitions([
            Environment::class => factory([EnvironmentFactory::class, 'create'])->parameter('options', $this->options),
            self::EXTENSIONS => add([get(RouteExtension::class)]),
        ]);
        if ($this->errorPages) {
            $builder->addDefinitions([HtmlErrorRenderer::class => autowire(ErrorPages::class)]);
        }
    }

    /**
     * Only a folder given as text: with `false` there is no cache, and a CacheInterface object does not say where
     * it keeps its files.
     */
    #[\Override]
    public function cacheDirectories(): array
    {
        $cache = $this->options['cache'] ?? false;
        return is_string($cache) && $cache !== '' ? [$cache] : [];
    }
}
