<?php

namespace Touch\Core;

use DI\Container;
use DI\ContainerBuilder;
use Exception;
use Touch\Core\Contracts\ServiceProvider;
use Touch\Core\Factories\Config as ConfigFactory;

use function DI\factory;

class Kernel
{
    protected ?Container $container = null;
    protected string $projectPath;
    protected string $nameConfig;
    protected ContainerBuilder $builder;

    /** @var ServiceProvider[] */
    protected array $providers = [];

    public function __construct(?string $projectPath = null)
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
        $filePath = $trace[0]['file'] ?? throw new Exception('Invalid file path');

        $this->projectPath = $this->makePath($projectPath ?? dirname(dirname($filePath)));
        $this->nameConfig = $projectPath === null || is_dir($projectPath) ? "config.yml" : basename($projectPath);

        $builder = new ContainerBuilder();
        $builder->addDefinitions(__DIR__ . "/../config.php");
        $builder->addDefinitions([
            "config" => factory([ConfigFactory::class, "create"])->parameter(
                "path",
                "{$this->projectPath}/{$this->nameConfig}",
            ),
            "path" => fn() => $this->projectPath,
        ]);
        $this->builder = $builder;
    }

    protected function makePath(string $path): string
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

    public function build(): void
    {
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
            throw new Exception("Done build kernel first");
        }
        return $this->container;
    }
}
