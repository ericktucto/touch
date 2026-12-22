<?php

namespace Touch\Core;

use DI\Container;
use DI\ContainerBuilder;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Factories\Config as ConfigFactory;

use function DI\factory;

/**
 * Collects the config path, the container definitions and the service providers of an application. Hand it to
 * Application::create() to build the container.
 *
 * @api
 */
final class Kernel
{
    private ?Container $container = null;
    private string $projectPath;
    private string $configFile;
    private ContainerBuilder $builder;

    /** @var ServiceProvider[] */
    private array $providers = [];

    /** True once build() starts: providers can no longer be added. */
    private bool $building = false;

    public function __construct(string $projectPath)
    {
        $this->projectPath = $this->makePath($projectPath);
        // makePath() keeps a directory as is and strips the file name of a config file
        $nameConfig = $this->projectPath === $projectPath ? "config.yml" : basename($projectPath);
        $this->configFile = "{$this->projectPath}/{$nameConfig}";

        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . "/../config.php");
        $builder->addDefinitions([
            // A value, not a closure: PHP-DI cannot compile a closure that uses $this.
            "path" => $this->projectPath,
        ]);
        $this->builder = $builder;
    }

    private function makePath(string $path): string
    {
        if (is_file($path)) {
            return dirname($path);
        }
        if (
            !file_exists($path)
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['yml', 'yaml', 'json', 'php'], true)
        ) {
            return dirname($path);
        }
        return $path;
    }

    public function add(string $alias, string $factoryName): void
    {
        $factory = factory([$factoryName, "create"]);

        $this->builder
            ->addDefinitions([
                $alias => $factory,
            ]);
    }

    public function getBuilder(): ContainerBuilder
    {
        return $this->builder;
    }

    /**
     * Adds service providers; register() and boot() run in the order they were added.
     *
     * @throws \LogicException if the kernel is being built or already built
     */
    public function addProvider(ServiceProvider ...$providers): static
    {
        if ($this->building) {
            throw new \LogicException("Cannot add providers once the kernel has started building");
        }
        foreach ($providers as $provider) {
            $this->providers[] = $provider;
        }
        return $this;
    }

    /** @return list<ServiceProvider> */
    public function getProviders(): array
    {
        return array_values($this->providers);
    }

    /**
     * Loads the config, registers the providers and builds the container.
     *
     * @internal Application::create() calls it: do not call it before.
     *
     * @throws \LogicException if build() was already called
     */
    public function build(): void
    {
        if ($this->building) {
            throw new \LogicException('A kernel can only be built once: give each application its own Kernel');
        }
        $this->building = true;
        // Read before the container exists: the `definitions` key has to reach the builder, because a compiled
        // container rejects definitions set at runtime. The object is never compiled, so each request reads the file.
        $config = ConfigFactory::create($this->configFile);

        foreach ($this->providers as $provider) {
            $provider->register($this->builder);
        }
        // Added after the providers: the last definition wins, and the ones of config.yml override all others.
        foreach (ConfigFactory::definitions($config, $this->projectPath) as $definitions) {
            $this->builder->addDefinitions($definitions);
        }
        // Last of all: 'config' belongs to Touch and no other definition replaces it.
        $this->builder->addDefinitions(['config' => $config]);
        $this->container = $this->builder->build();

        foreach ($this->providers as $provider) {
            $provider->boot($this->container);
        }
    }

    public function getContainer(): Container
    {
        if (!$this->container) {
            throw new \LogicException('Build the kernel first: call Application::create()');
        }
        return $this->container;
    }
}
