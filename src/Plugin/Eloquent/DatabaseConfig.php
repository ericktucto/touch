<?php

namespace Touch\Plugin\Eloquent;

/**
 * Validates the `databases` config key and translates it to Laravel connection arrays.
 *
 * @internal
 */
final class DatabaseConfig
{
    /**
     * The options that Laravel reads as booleans. A value from an environment variable is always text, and `"false"`
     * would be true.
     */
    private const array BOOLEANS = [
        'foreign_key_constraints',
        'mask_bindings_in_exception_messages',
        'multiple_active_result_sets',
        'odbc',
        'pooled',
        'pooling',
        'prefix_indexes',
        'readonly',
        'sticky',
        'strict',
        'use_db_after_connecting',
        'use_native_json',
        'use_native_jsonb',
        'use_upsert_alias',
    ];

    /**
     * PHP turns a numeric name such as `"0"` into the int 0 when it is used as a key, so the names are not always
     * strings: cast them where a string is needed.
     *
     * @var array<array-key, array<string, mixed>>
     */
    private array $connections = [];
    private string $default;

    /**
     * @param array<array-key, mixed> $databases
     */
    public function __construct(array $databases, private readonly string $projectPath)
    {
        $default = $databases['default'] ?? null;
        unset($databases['default']);

        if ($databases === []) {
            throw new \InvalidArgumentException(
                "EloquentProvider needs at least one connection in the 'databases' config key",
            );
        }
        foreach ($databases as $name => $connection) {
            $name = (string) $name;
            if (!is_array($connection) || !isset($connection['driver']) || !is_string($connection['driver'])) {
                throw new \InvalidArgumentException("Database connection '{$name}' must be an array with a 'driver'");
            }
            $this->connections[$name] = $this->translate($name, $connection);
        }

        if ($default === null) {
            $this->default = (string) array_key_first($this->connections);
        } elseif ((is_string($default) || is_int($default)) && isset($this->connections[(string) $default])) {
            // YAML reads a numeric name (`default: 0`) as an int
            $this->default = (string) $default;
        } else {
            $label = is_string($default) || is_int($default) ? (string) $default : get_debug_type($default);
            throw new \InvalidArgumentException("Default database connection '{$label}' is not defined");
        }
    }

    /**
     * @return array<array-key, array<string, mixed>> By name; a numeric name is an int key
     */
    public function connections(): array
    {
        return $this->connections;
    }

    public function defaultName(): string
    {
        return $this->default;
    }

    /**
     * @param array<array-key, mixed> $connection
     * @return array<string, mixed>
     */
    private function translate(string $name, array $connection): array
    {
        $aliases = ['dbname' => 'database', 'user' => 'username', 'path' => 'database'];
        foreach ($aliases as $touch => $laravel) {
            if (array_key_exists($touch, $connection)) {
                if (!array_key_exists($laravel, $connection)) {
                    $connection[$laravel] = $connection[$touch];
                }
                unset($connection[$touch]);
            }
        }

        foreach (self::BOOLEANS as $option) {
            $value = $connection[$option] ?? null;
            if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
                $connection[$option] = strtolower($value) === 'true';
            }
        }

        if ($connection['driver'] === 'mysql') {
            $connection['charset'] ??= 'utf8mb4';
        }
        if ($connection['driver'] === 'sqlite') {
            $database = $connection['database'] ?? null;
            if (!is_string($database) || $database === '') {
                throw new \InvalidArgumentException("Database connection '{$name}' (sqlite) needs a 'path'");
            }
            if ($database !== ':memory:' && !str_starts_with($database, '/')) {
                $relative = preg_replace('#^\./#', '', $database);
                $connection['database'] = rtrim($this->projectPath, '/') . '/' . $relative;
            }
        }
        /** @var array<string, mixed> $connection */
        return $connection;
    }
}
