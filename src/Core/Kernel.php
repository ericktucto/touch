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
    private string $nameConfig;
    private ContainerBuilder $builder;

    /** @var ServiceProvider[] */
    private array $providers = [];

    /** True once build() starts: providers can no longer be added. */
    private bool $building = false;

    public function __construct(string $projectPath)
    {
        $this->projectPath = $this->makePath($projectPath);
        // makePath() keeps a directory as is and strips the file name of a config file
        $this->nameConfig = $this->projectPath === $projectPath ? "config.yml" : basename($projectPath);

        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . "/../config.php");
        $builder->addDefinitions([
            "config" => factory([ConfigFactory::class, "create"])->parameter(
                "path",
                "{$this->projectPath}/{$this->nameConfig}",
            ),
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
     * Registers the providers and builds the container.
     *
     * @internal Application::create() calls it: calling it before builds the container twice.
     */
    public function build(): void
    {
        $this->building = true;
        foreach ($this->providers as $provider) {
            $provider->register($this->builder);
        }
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
