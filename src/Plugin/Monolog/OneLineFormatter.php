<?php

namespace Touch\Plugin\Monolog;

use Monolog\Formatter\LineFormatter;

/**
 * Monolog's LineFormatter with the stack traces, and the guarantee of Touch's default logger: a record is one line and
 * has no control characters, so that data of the client in a message cannot forge other lines nor send escape sequences
 * to a terminal.
 *
 * @internal
 */
final class OneLineFormatter extends LineFormatter
{
    public function __construct(bool $newline = true)
    {
        parent::__construct(
            format: $newline ? self::SIMPLE_FORMAT : rtrim(self::SIMPLE_FORMAT, "\n"),
            ignoreEmptyContextAndExtra: true,
            includeStacktraces: true,
        );
        // After the stack traces, which turn it on.
        $this->allowInlineLineBreaks(false);
    }

    #[\Override]
    public function stringify($value): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0A-\x1F\x7F]/',
            static fn(array $match): string => sprintf('\x%02x', ord($match[0])),
            parent::stringify($value),
        );
    }
}
