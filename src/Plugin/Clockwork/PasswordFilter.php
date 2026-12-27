<?php

namespace Touch\Plugin\Clockwork;

use Touch\Http\PasswordRule;

/**
 * The rule to hide passwords in what Clockwork saves: like its removePasswords(), but at any level and whatever the
 * case of the key.
 *
 * @internal
 */
final class PasswordFilter
{
    public const string HIDDEN = '*removed*';

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function hide(array $data): array
    {
        foreach ($data as $key => $value) {
            if (PasswordRule::matches($key)) {
                $data[$key] = self::HIDDEN;
            } elseif (is_array($value)) {
                $data[$key] = self::hide($value);
            }
        }
        return $data;
    }
}
