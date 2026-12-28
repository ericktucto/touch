<?php

namespace Touch\Plugin\Monolog;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\FallbackGroupHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Container\ContainerInterface;

/**
 * Builds the logger of MonologProvider. It is a class and not a closure so that PHP-DI can compile the container.
 * Both formats write the stack trace of the exceptions, and one line per record. A record that cannot be written to
 * the path goes to error_log(), as without Monolog.
 *
 * @internal
 */
final class LoggerFactory
{
    public static function create(ContainerInterface $container): Logger
    {
        $config = LoggingConfig::fromContainer($container);
        $stream = new StreamHandler($config->path, $config->level);
        $stream->setFormatter(self::formatter($config->json, newline: true));
        $errorLog = new ErrorLogHandler(level: $config->level);
        // error_log() ends the line itself.
        $errorLog->setFormatter(self::formatter($config->json, newline: false));

        return new Logger($config->channel, [new FallbackGroupHandler([$stream, $errorLog])]);
    }

    private static function formatter(bool $json, bool $newline): FormatterInterface
    {
        return $json
            ? new JsonFormatter(appendNewline: $newline, includeStacktraces: true)
            : new OneLineFormatter($newline);
    }
}
