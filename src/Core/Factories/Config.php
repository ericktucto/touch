<?php

namespace Touch\Core\Factories;

use Noodlehaus\Config as NoodlehausConfig;
use Touch\Exceptions\ConfigNotFoundException;
use Touch\Exceptions\InvalidConfigException;
use Touch\Http\TrustedProxies;

/**
 * Loads the config file, with its environment variables, and checks its structure.
 *
 * @internal
 */
final class Config
{
    private static array $allowed_environment = ["local", "production", "testing"];

    public static function create(string $path): NoodlehausConfig
    {
        self::checkExistsConfig($path);
        $config = InterpolatedConfig::load($path);
        $project_dir = dirname($path);
        $config->set('app.project_dir', $project_dir);
        self::checkStructConfig($config);

        return $config;
    }

    /**
     * The arrays returned by the files of the `definitions` config key, which are relative to the project path.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function definitions(NoodlehausConfig $config, string $projectPath): array
    {
        if (!$config->has('definitions')) {
            return [];
        }
        $paths = $config->get('definitions');
        if (!is_array($paths)) {
            throw new InvalidConfigException(
                "definitions key must be array",
                1,
            );
        }
        $definitions = [];
        foreach ($paths as $file) {
            $pathFile = "{$projectPath}/{$file}";
            if (!file_exists($pathFile)) {
                throw new InvalidConfigException(
                    "Not exists definitions file: {$pathFile}",
                    1,
                );
            }
            // In its own scope, so that the file cannot overwrite the variables of this method
            $values = (static fn(): mixed => require $pathFile)();
            if (!is_array($values)) {
                throw new InvalidConfigException("Definitions file must return an array: {$pathFile}", 1);
            }
            $definitions[] = $values;
        }

        return $definitions;
    }

    public static function checkStructConfig(NoodlehausConfig $config): void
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
            // An environment variable is always text
            $debug = $config->get("debug");
            if (is_string($debug) && in_array(strtolower($debug), ["true", "false"], true)) {
                $config->set("debug", strtolower($debug) === "true");
            }
            if (!is_bool($config->get("debug"))) {
                throw new InvalidConfigException("Config 'debug' must be true or false", 1);
            }
        } else {
            $config->set("debug", $config->get("env") === "local");
        }
        if ($config->has("trusted_proxies")) {
            $config->set("trusted_proxies", TrustedProxies::normalize($config->get("trusted_proxies")));
        }
    }
    public static function checkExistsConfig(string $path): string
    {
        if (file_exists($path)) {
            return $path;
        }
        throw new ConfigNotFoundException("Not exists config file: {$path}", 1);
    }
}
