<?php

namespace Touch\Http;

/**
 * Reads the `Accept` header to choose between the HTML and the JSON of an error.
 *
 * @internal
 */
final class AcceptHeader
{
    /**
     * Whether the client asks for HTML by name and with more weight than JSON. A wildcard never counts for HTML, and a
     * tie goes to JSON.
     */
    public static function prefersHtml(string $accept): bool
    {
        $ranges = self::ranges($accept);
        $html = max($ranges['text/html'] ?? 0.0, $ranges['application/xhtml+xml'] ?? 0.0);
        $json = max(
            self::quality($ranges, 'application/json'),
            self::quality($ranges, 'application/problem+json'),
        );
        return $html > 0.0 && $html > $json;
    }

    /**
     * The weight of an `application/*` type: the one of the most specific range that covers it (RFC 9110, section
     * 12.5.1).
     *
     * @param array<string, float> $ranges
     */
    private static function quality(array $ranges, string $type): float
    {
        return $ranges[$type] ?? $ranges['application/*'] ?? $ranges['*/*'] ?? 0.0;
    }

    /** @return array<string, float> the highest weight of each media range, by its name in lowercase */
    private static function ranges(string $accept): array
    {
        $ranges = [];
        foreach (explode(',', $accept) as $entry) {
            $parameters = explode(';', $entry);
            $type = strtolower(trim(array_shift($parameters)));
            $ranges[$type] = max($ranges[$type] ?? 0.0, self::weight($parameters));
        }
        return $ranges;
    }

    /**
     * The `q` parameter: 1 if there is none, 0 if it is not a number between 0 and 1.
     *
     * @param list<string> $parameters
     */
    private static function weight(array $parameters): float
    {
        foreach ($parameters as $parameter) {
            [$name, $value] = explode('=', $parameter, 2) + [1 => ''];
            if (strtolower(trim($name)) === 'q') {
                $value = trim($value);
                return is_numeric($value) && $value >= 0 && $value <= 1 ? (float) $value : 0.0;
            }
        }
        return 1.0;
    }
}
