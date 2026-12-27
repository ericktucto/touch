<?php

namespace Touch\Http;

/**
 * Which names hold a password: any that contains `pass`, whatever its case. The plugins that show request data share
 * it.
 *
 * @internal
 */
final class PasswordRule
{
    public static function matches(int|string $name): bool
    {
        return stripos((string) $name, 'pass') !== false;
    }
}
