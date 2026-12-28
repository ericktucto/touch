<?php

namespace Touch\Http;

use InvalidArgumentException;
use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * Token buckets in a PSR-6 cache pool.
 *
 * It is not atomic: PSR-6 cannot lock between reading a bucket and saving it, so requests of the same client that
 * arrive at once may read the same tokens, and a few more than the limit pass.
 *
 * @api
 */
final class CacheRateLimitStorage implements RateLimitStorage
{
    /** What the error of a float can take from a token that is due. */
    private const float EPSILON = 1e-6;

    /** A year: nothing waits or is kept longer, also for numbers that would not fit in an int. */
    private const int LONGEST_WAIT = 31_536_000;

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    /**
     * @throws InvalidArgumentException When `$max` or `$perSeconds` are less than 1
     * @throws RuntimeException When the pool does not save the bucket
     */
    #[Override]
    public function take(string $key, int $max, int $perSeconds): RateLimitResult
    {
        if ($max < 1 || $perSeconds < 1) {
            throw new InvalidArgumentException("max and perSeconds must be at least 1, got {$max} and {$perSeconds}");
        }
        $capacity = (float) $max;
        // the seconds it takes to get one token back
        $interval = (float) $perSeconds / $capacity;

        $item = $this->pool->getItem($key);
        $now = (float) $this->clock->now()->format('U.u');
        [$tokens, $savedAt] = self::bucket($item) ?? [$capacity, $now];
        $tokens = max(0.0, min($capacity, $tokens + max(0.0, $now - $savedAt) / $interval));

        // Nothing is saved when the request is rejected: the last saved bucket still says how it refills.
        if ($tokens < 1.0 - self::EPSILON) {
            // Rounded to the microsecond first, or the error of a float would add a whole second when rounding up.
            return new RateLimitResult(false, 0, self::seconds(round((1.0 - $tokens) * $interval, 6)));
        }
        $tokens = max(0.0, $tokens - 1.0);

        // Never an earlier time than the saved one: a clock that goes back must not refill the same seconds twice.
        $item->set([$tokens, max($now, $savedAt)]);
        // Once the bucket would be full again there is nothing to remember: no item means a full one.
        $item->expiresAfter(self::seconds(($capacity - $tokens) * $interval));
        // Many pools do not throw when they are down: without this, the limit would be off and nobody would know.
        if (!$this->pool->save($item)) {
            throw new RuntimeException('The rate limit could not be saved: the cache pool did not save it');
        }

        // A float cannot tell PHP_INT_MAX from the numbers near it, so it is kept in range before and after the cast.
        return new RateLimitResult(true, min($max - 1, (int) min($tokens, 2 ** 53)));
    }

    /**
     * The tokens and when they were saved; null when there is no item or it holds something this class did not save.
     *
     * @return array{float, float}|null
     */
    private static function bucket(CacheItemInterface $item): ?array
    {
        $value = $item->isHit() ? $item->get() : null;
        if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
            return null;
        }
        [$tokens, $savedAt] = $value;
        $numbers = (is_int($tokens) || is_float($tokens)) && (is_int($savedAt) || is_float($savedAt));

        return $numbers ? [(float) $tokens, (float) $savedAt] : null;
    }

    /** Whole seconds, rounded up, from 1 to a year. */
    private static function seconds(float $seconds): int
    {
        return (int) max(1.0, min((float) self::LONGEST_WAIT, ceil($seconds)));
    }
}
