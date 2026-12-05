<?php

namespace Touch\Core\Factories;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\{Connection, ConnectionResolver};
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use InvalidArgumentException;
use PDO;
use Psr\Container\ContainerInterface;

class EloquentConnection
{
    public static function create(ContainerInterface $container)
    {
        /** @var \Noodlehaus\Config $config */
        $config = $container->get("config");
        $databases = $config->get("databases", []);

        $dispatcher = $container->get(Dispatcher::class);
        $connections = static::createConnections($databases, $dispatcher);

        $resolver = new ConnectionResolver($connections);
        $resolver->setDefaultConnection(
            static::getDefaultNameConnection($databases),
        );

        return $resolver;
    }

    protected static function getDefaultNameConnection(array $databases): string
    {
        if (array_key_exists("default", $databases)) {
            return $databases["default"];
        }
        $names = array_keys($databases);
        $filtered = array_values(array_filter($names, fn($name) => $name !== "default"));

        if ($filtered === []) {
            throw new InvalidArgumentException("Don't have configured database in 'databases' key");
        }

        return $filtered[0];
    }

    protected static function createConnections(array $databases, Dispatcher $dispatcher): array
    {
        $connections = [];
        foreach ($databases as $connName => $configDb) {
            // continue if is default
            if ($connName === "default") {
                continue;
            }

            $driver = $configDb["driver"];

            $conn = match ($driver) {
                "mysql" => static::buildMysqlConnection(
                    $configDb,
                ),
                "sqlite" => static::buildSqliteConnection(
                    $configDb,
                ),
                default => throw new InvalidArgumentException(
                    "Driver {$driver} not supported in '{$connName}' connection.",
                ),
            };

            $conn->setEventDispatcher($dispatcher);
            $connections[$connName] = $conn;
        }

        return $connections;
    }

    protected static function buildMysqlConnection(array $config): Connection
    {
        $host = $config["host"];
        $dbname = $config["dbname"];
        $user = $config["user"];
        $password = $config["password"];
        $pdo = fn() => new PDO("mysql:host={$host};dbname={$dbname}", $user, $password);
        $conn = new Connection($pdo, $dbname);
        $conn->setQueryGrammar(new MySqlGrammar());
        return $conn;
    }

    protected static function buildSqliteConnection(array $config): Connection
    {
        $path = $config["path"];
        $pdo = fn() => new PDO("sqlite:{$path}");
        $conn = new Connection($pdo);
        $conn->setQueryGrammar(new SQLiteGrammar());
        return $conn;
    }
}
