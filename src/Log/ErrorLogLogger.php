<?php

namespace Touch\Log;

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Default logger: writes to PHP's error_log(), which goes to stderr under FPM or Docker. Replace it by registering
 * a Psr\Log\LoggerInterface in the container.
 *
 * A record is one physical line, so that whoever controls part of a message (the message of an exception can hold
 * data of the client, such as the bindings of a failed query) cannot forge other lines: the line breaks of the
 * message and of the stack trace are written as the two characters `\n` (and `\r`), and the other control characters
 * (0x00-0x1F except the tab, and 0x7F) as `\xHH`, so they cannot send escape sequences to a terminal either.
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
        error_log(self::oneLine($line));
    }

    /**
     * Line breaks and control characters (CWE-117): `\r` and `\n` become the characters backslash and `r` or `n`;
     * the others, except the tab, become `\xHH`.
     */
    private static function oneLine(string $text): string
    {
        $escapes = ["\r" => '\r', "\n" => '\n', "\x7f" => '\x7f'];
        for ($byte = 0; $byte < 0x20; $byte++) {
            if ($byte !== 0x09) {
                $escapes[chr($byte)] ??= sprintf('\x%02x', $byte);
            }
        }

        return strtr($text, $escapes);
    }
}
