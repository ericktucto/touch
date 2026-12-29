<?php

namespace Touch\Tests\Plugin\Twig;

use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Core\Contracts\AbstractServiceProvider;
use Touch\Core\Kernel;
use Touch\Plugin\Twig\EngineTemplate;
use Touch\Plugin\Twig\TwigProvider;
use Twig\Cache\NullCache;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\ExtensionInterface;
use Twig\TwigFunction;

class TwigProviderTest extends TestCase
{
    private function buildKernel(string $config, ?TwigProvider $provider = new TwigProvider()): Kernel
    {
        $kernel = new Kernel($config);
        if ($provider !== null) {
            $kernel->addProvider($provider);
        }
        $kernel->build();
        return $kernel;
    }

    private function fixture(string $name): string
    {
        return __DIR__ . "/../Fixtures/{$name}";
    }

    #[Test]
    public function the_cache_folder_can_be_emptied(): void
    {
        $provider = new TwigProvider(['cache' => '/app/var/cache/twig']);

        $this->assertSame(['/app/var/cache/twig'], $provider->cacheDirectories());
    }

    #[Test]
    public function a_relative_cache_folder_is_given_as_it_is(): void
    {
        $this->assertSame(['var/cache/twig'], (new TwigProvider(['cache' => 'var/cache/twig']))->cacheDirectories());
    }

    #[Test]
    public function without_a_cache_folder_there_is_nothing_to_empty(): void
    {
        $this->assertSame([], (new TwigProvider())->cacheDirectories());
        $this->assertSame([], (new TwigProvider(['cache' => false]))->cacheDirectories());
        $this->assertSame([], (new TwigProvider(['cache' => '']))->cacheDirectories());
        $this->assertSame([], (new TwigProvider(['cache' => new NullCache()]))->cacheDirectories());
    }

    #[Test]
    public function engine_template_renders_a_view_as_html_response(): void
    {
        $engine = $this->buildKernel($this->fixture('production.yml'))->getContainer()->get(EngineTemplate::class);
        $response = $engine->render('users.index', ['name' => 'erick']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/html', $response->getHeaderLine('content-type'));
        $this->assertStringContainsString('<h1>Hello erick</h1>', (string) $response->getBody());
    }

    #[Test]
    public function environment_is_in_the_container(): void
    {
        $container = $this->buildKernel($this->fixture('production.yml'))->getContainer();
        $this->assertInstanceOf(Environment::class, $container->get(Environment::class));
        $this->assertSame($container->get(Environment::class), $container->get(Environment::class));
    }

    #[Test]
    public function custom_relative_views_directory(): void
    {
        $engine = $this->buildKernel($this->fixture('twig-custom-views.yml'))->getContainer()
            ->get(EngineTemplate::class);
        $body = (string) $engine->render('index', ['name' => 'x'])->getBody();
        $this->assertStringContainsString('<p>custom x</p>', $body);
    }

    #[Test]
    public function absolute_views_directory(): void
    {
        $dir = sys_get_temp_dir() . '/touch-twig-' . uniqid();
        mkdir($dir);
        try {
            $templates = realpath($this->fixture('templates'));
            file_put_contents("{$dir}/config.yml", "env: testing\nviews: {$templates}/\n");
            $engine = $this->buildKernel($dir)->getContainer()->get(EngineTemplate::class);
            $this->assertStringContainsString(
                '<p>custom y</p>',
                (string) $engine->render('index', ['name' => 'y'])->getBody(),
            );
        } finally {
            @unlink("{$dir}/config.yml");
            @rmdir($dir);
        }
    }

    #[Test]
    public function options_reach_the_environment(): void
    {
        $strict = $this->buildKernel($this->fixture('production.yml'), new TwigProvider(['strict_variables' => true]));
        $this->assertTrue($strict->getContainer()->get(Environment::class)->isStrictVariables());

        $default = $this->buildKernel($this->fixture('production.yml'));
        $this->assertFalse($default->getContainer()->get(Environment::class)->isStrictVariables());
    }

    #[Test]
    public function views_must_be_a_string(): void
    {
        $container = $this->buildKernel($this->fixture('twig-views-not-string.yml'))->getContainer();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Config 'views' must be a string");
        $container->get(Environment::class);
    }

    #[Test]
    public function without_provider_twig_is_not_in_the_core(): void
    {
        $without = $this->buildKernel($this->fixture('production.yml'), null)->getContainer();
        $this->assertNotContains(Environment::class, $without->getKnownEntryNames());

        $with = $this->buildKernel($this->fixture('production.yml'))->getContainer();
        $this->assertContains(Environment::class, $with->getKnownEntryNames());
    }

    #[Test]
    public function the_environment_gets_the_extensions_of_the_other_plugins(): void
    {
        $extension = new class extends AbstractExtension {
            #[\Override]
            public function getFunctions(): array
            {
                return [new TwigFunction('from_plugin', fn(): string => 'ok')];
            }
        };
        $plugin = new class ($extension) extends AbstractServiceProvider {
            public function __construct(private readonly ExtensionInterface $extension) {}

            #[\Override]
            public function register(ContainerBuilder $builder): void
            {
                $builder->addDefinitions([TwigProvider::EXTENSIONS => \DI\add([$this->extension])]);
            }
        };
        $kernel = new Kernel($this->fixture('production.yml'));
        $kernel->addProvider($plugin, new TwigProvider());
        $kernel->build();

        $twig = $kernel->getContainer()->get(Environment::class);

        $this->assertSame('ok', $twig->createTemplate('{{ from_plugin() }}')->render());
    }
}
