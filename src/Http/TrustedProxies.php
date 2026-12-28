<?php

namespace Touch\Http;

use Psr\Http\Message\ServerRequestInterface;
use Touch\Exceptions\InvalidConfigException;

/**
 * The `trusted_proxies` config key: who can say, with the `X-Forwarded-*` headers, the scheme, host, port and client IP
 * of a request. The headers are read as Symfony reads them: the first value of `Proto`, `Host` and `Port`, and `For`
 * from the right, skipping the trusted proxies. One difference: an entry of `For` that is not an IP ends the search,
 * instead of being skipped, so that nothing written to the left of it is taken for the client.
 *
 * A value that is not valid is not used, and the request keeps what PHP saw. An IPv4 inside an IPv6
 * (`::ffff:1.2.3.4`, as a dual stack server gives it) is that IPv4.
 *
 * @internal
 */
final class TrustedProxies
{
    /** Attribute of the request with the IP of the client, when a trusted proxy gave it. */
    public const string CLIENT_IP = 'touch.client_ip';

    /** The first 12 bytes of an IPv4-mapped IPv6 address. */
    private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xFF\xFF";

    /** A host name, an IPv4 or an IPv6 in brackets, with an optional port. */
    private const string HOST = '/^(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\.?)(?::(\d{1,5}))?$/D';

    /** @param '*'|list<string> $proxies As normalize() gives them. */
    public function __construct(private readonly string|array $proxies) {}

    /**
     * Checks the value of the config key. The message gives the position of a wrong entry, not its text: a variable
     * that is not the expected one could hold a secret.
     *
     * @return '*'|list<string> `'*'` or the IPs and CIDR ranges
     * @throws InvalidConfigException
     */
    public static function normalize(mixed $value): string|array
    {
        if (is_string($value)) {
            if (trim($value) === '*') {
                return '*';
            }
            $value = explode(',', $value);
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid("it must be '*', a list or a comma separated text");
        }

        $proxies = [];
        foreach ($value as $position => $entry) {
            if (!is_string($entry)) {
                throw self::invalid('entry ' . ($position + 1) . ' is not a text');
            }
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (!self::isRange($entry)) {
                $reason = match (true) {
                    $entry === '*' => "is '*', which only works on its own, not in a list",
                    str_contains($entry, '/') => 'is not a valid CIDR range: an IP and a prefix, up to 32 for IPv4 '
                        . 'and 128 for IPv6',
                    default => 'is not an IP or a CIDR range',
                };
                throw self::invalid('entry ' . ($position + 1) . " {$reason}");
            }
            $proxies[] = $entry;
        }

        return $proxies;
    }

    /**
     * The request with the URI and the client IP that the proxy gives, or as it is if who connects is not trusted.
     *
     * @template T of ServerRequestInterface
     * @param T $request
     * @return T
     */
    public function apply(ServerRequestInterface $request, string $remoteAddr): ServerRequestInterface
    {
        $remoteAddr = self::unmapped($remoteAddr);
        // With '*' only who connects is trusted, whatever its address is. Without a valid one, nobody is.
        $proxies = $this->proxies === '*' ? [$remoteAddr] : $this->proxies;
        if (!self::isTrusted($remoteAddr, $proxies)) {
            return $request;
        }

        $request = $this->withForwardedUri($request);
        $client = self::forwardedClient($request->getHeaderLine('X-Forwarded-For'), $proxies);

        return $client === null ? $request : $request->withAttribute(self::CLIENT_IP, $client);
    }

    /**
     * The IP of the client of any request: the one a trusted proxy gave or, without it, the `REMOTE_ADDR` that PHP saw
     * (`''` if there is none).
     */
    public static function clientIp(ServerRequestInterface $request): string
    {
        $ip = $request->getAttribute(self::CLIENT_IP) ?? $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return is_string($ip) ? self::unmapped($ip) : '';
    }

    /** The IPv4 of an IPv4-mapped IPv6 address such as `::ffff:1.2.3.4`; any other text as it is. */
    public static function unmapped(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $address = (string) inet_pton($ip);

        return str_starts_with($address, self::MAPPED) ? (string) inet_ntop(substr($address, 12)) : $ip;
    }

    /**
     * @template T of ServerRequestInterface
     * @param T $request
     * @return T
     */
    private function withForwardedUri(ServerRequestInterface $request): ServerRequestInterface
    {
        $proto = strtolower(self::first($request, 'X-Forwarded-Proto'));
        $proto = $proto === 'http' || $proto === 'https' ? $proto : null;
        $host = self::hostAndPort(self::first($request, 'X-Forwarded-Host'));
        $port = self::port(self::first($request, 'X-Forwarded-Port'));
        if ($proto === null && $host === null && $port === null) {
            return $request;
        }

        $uri = $request->getUri();
        if ($proto !== null) {
            $uri = $uri->withScheme($proto);
        }
        if ($host !== null) {
            $uri = $uri->withHost($host[0]);
        }
        if ($port === null) {
            // The port PHP saw is the one of the connection with the proxy: the one of the client is in the host, or is
            // the default of the scheme.
            $seen = $host ?? self::hostAndPort($request->getHeaderLine('Host'));
            $uri = $seen === null ? $uri : $uri->withPort($seen[1]);
        } else {
            $uri = $uri->withPort($port);
        }

        return $request->withUri($uri);
    }

    /** The first value of a header that a chain of proxies may have added to. */
    private static function first(ServerRequestInterface $request, string $header): string
    {
        return trim(explode(',', $request->getHeaderLine($header))[0]);
    }

    /** @return array{string, int|null}|null */
    private static function hostAndPort(string $value): ?array
    {
        if (preg_match(self::HOST, $value, $match) !== 1) {
            return null;
        }
        [$host, $text] = [$match[1], $match[2] ?? ''];
        if ($host[0] === '[' && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        $port = self::port($text);

        return $text !== '' && $port === null ? null : [$host, $port];
    }

    private static function port(string $value): ?int
    {
        if (preg_match('/^\d{1,5}$/D', $value) !== 1) {
            return null;
        }
        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * The first IP from the right that is not of a trusted proxy: the ones to its left could be written by the client.
     * If all are trusted, the leftmost one.
     *
     * @param list<string> $proxies
     */
    private static function forwardedClient(string $forwardedFor, array $proxies): ?string
    {
        $client = null;
        foreach (array_reverse(explode(',', $forwardedFor)) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            // Some proxies add the port: `1.2.3.4:5678` or `[::1]:80`.
            if (preg_match('/^(?:\[([^\]]*)\](?::\d+)?|(\d+(?:\.\d+){3}):\d+)$/D', $entry, $match) === 1) {
                $entry = $match[2] ?? $match[1];
            }
            if (filter_var($entry, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $client = self::unmapped($entry);
            if (!self::isTrusted($client, $proxies)) {
                break;
            }
        }

        return $client;
    }

    /** True if the text is an IP or a CIDR range. */
    private static function isRange(string $range): bool
    {
        [$network, $bits] = explode('/', $range, 2) + [1 => null];
        if (filter_var($network, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $bits === null
            || (preg_match('/^\d{1,3}$/D', $bits) === 1 && (int) $bits <= (str_contains($network, ':') ? 128 : 32));
    }

    /** @param list<string> $proxies */
    private static function isTrusted(string $ip, array $proxies): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        // The IP comes unmapped: a range written as a mapped one has to be read the same way.
        $address = (string) inet_pton($ip);
        foreach ($proxies as $range) {
            [$network, $bits] = explode('/', $range, 2) + [1 => null];
            $network = (string) inet_pton($network);
            $bits = $bits === null ? strlen($network) * 8 : (int) $bits;
            if ($bits >= 96 && str_starts_with($network, self::MAPPED)) {
                [$network, $bits] = [substr($network, 12), $bits - 96];
            }
            // An IPv4 is never in an IPv6 range, nor the other way around.
            if (strlen($network) !== strlen($address)) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $mask = (0xFF << (8 - $bits % 8)) & 0xFF;
            if (
                substr($address, 0, $bytes) === substr($network, 0, $bytes)
                && ($mask === 0 || (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask))
            ) {
                return true;
            }
        }

        return false;
    }

    private static function invalid(string $reason): InvalidConfigException
    {
        return new InvalidConfigException("Config 'trusted_proxies' is not valid: {$reason}", 1);
    }
}
