<?php

namespace Touch\Http;

/**
 * Where the token buckets of RateLimit are kept.
 *
 * It has one method, the whole operation on a bucket, so that a storage that can do it in one step (a Redis script)
 * can be atomic.
 *
 * @api
 */
interface RateLimitStorage
{
    /**
     * Takes one token, if there is one, from the bucket of a key. The bucket holds `$max` tokens and gets `$max` more
     * every `$perSeconds` seconds, little by little. A key that has no bucket yet has a full one.
     */
    public function take(string $key, int $max, int $perSeconds): RateLimitResult;
}
