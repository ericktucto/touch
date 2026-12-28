<?php

namespace Touch\Http;

use Closure;
use InvalidArgumentException;
use League\Route\Http\Exception as HttpException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Limits how many requests of each client a route or a group accepts, with a token bucket: a burst of up to `max`
 * requests, and then `max` every `perSeconds`. Nothing is limited unless you add it.
 *
 * The limits with the same name share their buckets, those with different names do not. The client is its IP (an IPv6
 * one by its /64 prefix), unless `by` says who it is.
 *
 * @api
 */
final class RateLimit implements MiddlewareInterface
{
    private const int LARGEST_MAX = 1_000_000;

    /** A year. */
    private const int LONGEST_PERIOD = 31_536_000;

    /**
     * @param (Closure(ServerRequestInterface): (string|int|null))|null $by who the client of a request is; when there
     *        is no `by`, or it gives null or `''`, its IP
     * @throws InvalidArgumentException When the name is empty, or `max` or `perSeconds` are out of range
     */
    public function __construct(
        private readonly RateLimitStorage $storage,
        private readonly string $name,
        private readonly int $max,
        private readonly int $perSeconds,
        private readonly ?Closure $by = null,
    ) {
        // Checked here so that a mistake fails where the route is defined, not on its first request.
        if ($name === '') {
            throw new InvalidArgumentException('The name of a rate limit cannot be empty');
        }
        if ($max < 1 || $max > self::LARGEST_MAX) {
            throw new InvalidArgumentException(
                "The rate limit '{$name}' needs a max from 1 to " . self::LARGEST_MAX . ", got {$max}",
            );
        }
        if ($perSeconds < 1 || $perSeconds > self::LONGEST_PERIOD) {
            throw new InvalidArgumentException(
                "The rate limit '{$name}' needs perSeconds from 1 to " . self::LONGEST_PERIOD . ", got {$perSeconds}",
            );
        }
    }

    /**
     * @throws HttpException With a 429 and `Retry-After` when the client has no tokens left
     */
    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $result = $this->storage->take($this->key($this->client($request)), $this->max, $this->perSeconds);

        if (!$result->allowed) {
            throw new HttpException(429, headers: [
                'Retry-After' => (string) $result->retryAfter,
                'X-RateLimit-Limit' => (string) $this->max,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        return $handler->handle($request)
            ->withHeader('X-RateLimit-Limit', (string) $this->max)
            ->withHeader('X-RateLimit-Remaining', (string) $result->remaining);
    }

    private function client(ServerRequestInterface $request): string
    {
        $client = $this->by === null ? '' : (string) ($this->by)($request);

        return $client !== '' ? $client : self::network(TrustedProxies::clientIp($request));
    }

    /**
     * A client usually has a whole IPv6 /64 and could take a new address for each request, so it counts as one. An IPv4
     * stays as it is.
     */
    private static function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $prefix = substr((string) inet_pton($ip), 0, 8);

        return (string) inet_ntop($prefix . str_repeat("\0", 8)) . '/64';
    }

    /**
     * A hash, so that any name and client make a key that PSR-6 allows (up to 64 characters are sure to work) and the
     * cache does not show the IPs. They are hashed, not encrypted: who can read the cache could still guess them.
     */
    private function key(string $client): string
    {
        // serialize() keeps the two apart whatever bytes they have.
        return 'touch.rate.' . substr(hash('sha256', serialize([$this->name, $client])), 0, 32);
    }
}
