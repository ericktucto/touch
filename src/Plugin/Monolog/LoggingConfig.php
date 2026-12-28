<?php

namespace Touch\Plugin\Monolog;

use InvalidArgumentException;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;

/**
 * Validates the `logging` config key and gives its values, with the defaults.
 *
 * @internal
 */
final class LoggingConfig
{
    private const array OPTIONS = ['path', 'level', 'format', 'channel'];

    private const array LEVELS = [
        LogLevel::DEBUG => Level::Debug,
        LogLevel::INFO => Level::Info,
        LogLevel::NOTICE => Level::Notice,
        LogLevel::WARNING => Level::Warning,
        LogLevel::ERROR => Level::Error,
        LogLevel::CRITICAL => Level::Critical,
        LogLevel::ALERT => Level::Alert,
        LogLevel::EMERGENCY => Level::Emergency,
    ];

    private const array FORMATS = ['line', 'json'];

    private function __construct(
        /** A stream such as `php://stderr`, or an absolute path. */
        public readonly string $path,
        public readonly Level $level,
        public readonly bool $json,
        public readonly string $channel,
    ) {}

    public static function fromContainer(ContainerInterface $container): self
    {
        $projectPath = (string) $container->get('path');

        return self::fromValue($container->get('config')->get('logging', []), $projectPath);
    }

    /**
     * @param mixed $logging The value of the `logging` key
     * @throws InvalidArgumentException
     */
    public static function fromValue(mixed $logging, string $projectPath): self
    {
        $logging ??= [];
        if (!is_array($logging)) {
            throw new InvalidArgumentException("Config 'logging' must be a map of options");
        }
        $unknown = array_diff(array_map(strval(...), array_keys($logging)), self::OPTIONS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("Unknown option of config 'logging': " . implode(', ', $unknown));
        }

        $path = self::text($logging, 'path', 'php://stderr');
        if (!str_contains($path, '://') && !str_starts_with($path, '/')) {
            $path = rtrim($projectPath, '/') . '/' . (string) preg_replace('#^\./#', '', $path);
        }
        $level = self::LEVELS[strtolower(self::text($logging, 'level', LogLevel::DEBUG))] ?? null;
        if ($level === null) {
            throw new InvalidArgumentException(
                "Config 'logging.level' must be one of: " . implode(', ', array_keys(self::LEVELS)),
            );
        }
        $format = strtolower(self::text($logging, 'format', 'line'));
        if (!in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Config 'logging.format' must be 'line' or 'json'");
        }

        return new self($path, $level, $format === 'json', self::text($logging, 'channel', 'app'));
    }

    /** @param array<array-key, mixed> $logging */
    private static function text(array $logging, string $option, string $default): string
    {
        $value = array_key_exists($option, $logging) ? $logging[$option] : $default;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException("Config 'logging.{$option}' must be a text that is not empty");
        }

        return $value;
    }
}
