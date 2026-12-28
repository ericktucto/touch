<?php

namespace Touch\Http;

/**
 * What happened when a request asked a bucket for a token.
 *
 * @api
 */
final readonly class RateLimitResult
{
    /**
     * @param bool $allowed whether there was a token
     * @param int $remaining the whole tokens left in the bucket
     * @param int $retryAfter the seconds to wait for the next token, at least 1; 0 when the request is allowed
     */
    public function __construct(
        public bool $allowed,
        public int $remaining,
        public int $retryAfter = 0,
    ) {}
}
