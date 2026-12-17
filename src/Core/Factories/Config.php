<?php

namespace Touch\Core\Factories;

use Noodlehaus\Config as NoodlehausConfig;
use Psr\Container\ContainerInterface;
use Touch\Exceptions\ConfigNotFoundException;
use Touch\Exceptions\InvalidConfigException;

/**
 * Loads the config file into the container and checks its structure.
 *
 * @internal
 */
final class Config
{
    private static array $allowed_environment = ["local", "production", "testing"];

    public static function create(
        string $path,
        ContainerInterface $container,
    ): NoodlehausConfig {
        self::checkExistsConfig($path, $container);
        $config = NoodlehausConfig::load($path);
        $project_dir = dirname($path);
        $config->set('app.project_dir', $project_dir);
        self::checkStructConfig($config, $container);

        // EXIST MORE DEFINITIONS
        if ($config->has('definitions')) {
            self::addDefinitions($config, $container);
        }

        return $config;
    }

    public static function addDefinitions(
        NoodlehausConfig $config,
        ContainerInterface $container,
    ): void {
        $definitions = $config->get('definitions');
        if (!is_array($definitions)) {
            throw new InvalidConfigException(
                "definitions key must be array",
                1,
            );
        }
        $path = $container->get('path');
        foreach ($definitions as $file) {
            $pathFile = "{$path}/{$file}";
            if (!file_exists($pathFile)) {
                throw new InvalidConfigException(
                    "Not exists definitions file: {$pathFile}",
                    1,
                );
            }
            $values = require $pathFile;
            foreach ($values as $alias => $factory) {
                $container->set($alias, $factory);
            }
        }
    }

    public static function checkStructConfig(NoodlehausConfig $config, ContainerInterface $container)
    {
        if (
            !$config->has("env")
            || !in_array($config->get("env"), self::$allowed_environment, true)
        ) {
            throw new InvalidConfigException(
                "Not Found Config 'env', please create 'env' key in config "
                . "and use values 'local', 'testing' or 'production'",
                1,
            );
        }
        if ($config->has("debug")) {
            if (!is_bool($config->get("debug"))) {
                throw new InvalidConfigException("Config 'debug' must be true or false", 1);
            }
        } else {
            $config->set("debug", $config->get("env") === "local");
        }
    }
    public static function checkExistsConfig(string $path, ContainerInterface $container)
    {
        if (file_exists($path)) {
            return $path;
        }
        throw new ConfigNotFoundException("Not exists config file: {$path}", 1);
    }
}
