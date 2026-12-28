<?php

namespace Touch\Tests\Integration\Fixtures\RateLimit;

use DateInterval;
use DateTimeInterface;
use LogicException;
use Override;
use Psr\Cache\CacheItemInterface;

/** An item of MemoryPool. It only knows the expiry in seconds, the one Touch uses. */
final class MemoryItem implements CacheItemInterface
{
    public ?int $lifetime = null;

    public function __construct(
        private readonly string $key,
        private mixed $value,
        private readonly bool $hit,
    ) {}

    #[Override]
    public function getKey(): string
    {
        return $this->key;
    }

    #[Override]
    public function get(): mixed
    {
        return $this->value;
    }

    #[Override]
    public function isHit(): bool
    {
        return $this->hit;
    }

    #[Override]
    public function set(mixed $value): static
    {
        $this->value = $value;
        return $this;
    }

    #[Override]
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        throw new LogicException('Not used');
    }

    #[Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        assert(is_int($time));
        $this->lifetime = $time;
        return $this;
    }
}
