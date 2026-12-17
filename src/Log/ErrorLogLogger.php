<?php

namespace Touch\Log;

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Default logger: writes to PHP's error_log(), which goes to stderr under FPM or Docker. Replace it by registering
 * a Psr\Log\LoggerInterface in the container.
 *
 * @internal
 */
final class ErrorLogLogger extends AbstractLogger
{
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || ($value instanceof Stringable && !$value instanceof Throwable)) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }
        $line = '[' . (is_scalar($level) || $level instanceof Stringable ? (string) $level : 'log') . '] '
            . strtr((string) $message, $replace);
        $exception = $context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $line .= "\n" . (string) $exception;
        }
        error_log($line);
    }
}
