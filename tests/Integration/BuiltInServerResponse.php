<?php

namespace Touch\Tests\Integration;

/**
 * What a BuiltInServer answered: the status, every header (a name can come more than once, like Set-Cookie) and the
 * raw body.
 */
final class BuiltInServerResponse
{
    /**
     * @param list<string> $lines The header lines as they arrived, such as `Content-Type: text/html`.
     * @param array<string, list<string>> $headers Values by lowercase name, in the order they arrived.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $reason,
        public readonly array $lines,
        private readonly array $headers,
        public readonly string $body,
    ) {}

    /**
     * @param list<string> $lines The status line followed by the header lines, as PHP's HTTP client gives them.
     */
    public static function fromLines(array $lines, string $body): self
    {
        preg_match('#^HTTP/\S+ (\d{3})(?: (.*))?$#', array_shift($lines) ?? '', $status);

        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)][] = trim($value);
        }

        return new self((int) ($status[1] ?? 0), $status[2] ?? '', $lines, $headers, $body);
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /** @return list<string> */
    public function headerValues(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    /** The first value of the header, or an empty string if it did not come. */
    public function header(string $name): string
    {
        return $this->headerValues($name)[0] ?? '';
    }

    /** @return array<array-key, mixed> */
    public function json(): array
    {
        $json = json_decode($this->body, true);
        return is_array($json) ? $json : [];
    }
}
