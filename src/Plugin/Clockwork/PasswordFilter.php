<?php

namespace Touch\Plugin\Clockwork;

/**
 * The rule to hide passwords in what Clockwork saves: like its removePasswords(), but at any level and whatever the
 * case of the key.
 *
 * @internal
 */
final class PasswordFilter
{
    public const string HIDDEN = '*removed*';

    public static function isPassword(int|string $key): bool
    {
        return stripos((string) $key, 'pass') !== false;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function hide(array $data): array
    {
        foreach ($data as $key => $value) {
            if (self::isPassword($key)) {
                $data[$key] = self::HIDDEN;
            } elseif (is_array($value)) {
                $data[$key] = self::hide($value);
            }
        }
        return $data;
    }
}
