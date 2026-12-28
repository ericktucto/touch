<?php

namespace Touch\Tests\Integration\Fixtures\RateLimit;

use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

/** A PSR-6 pool in memory, so that the core tests need no cache package. Its items expire by the fake clock. */
final class MemoryPool implements CacheItemPoolInterface
{
    /** @var array<string, array{value: mixed, expiresAt: float}> */
    public array $saved = [];

    public function __construct(
        private readonly FakeClock $clock,
        public bool $throws = false,
        public bool $saves = true,
    ) {}

    #[Override]
    public function getItem(string $key): CacheItemInterface
    {
        if ($this->throws) {
            throw new RuntimeException('cache down');
        }
        $entry = $this->saved[$key] ?? null;
        $hit = $entry !== null && $entry['expiresAt'] > $this->clock->timestamp();

        return new MemoryItem($key, $hit ? $entry['value'] : null, $hit);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        assert($item instanceof MemoryItem);
        if ($this->saves) {
            $this->saved[$item->getKey()] = [
                'value' => $item->get(),
                'expiresAt' => $this->clock->timestamp() + (int) $item->lifetime,
            ];
        }
        return $this->saves;
    }

    #[Override]
    public function getItems(array $keys = []): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->getItem($key);
        }
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    #[Override]
    public function clear(): bool
    {
        $this->saved = [];
        return true;
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        unset($this->saved[$key]);
        return true;
    }

    #[Override]
    public function deleteItems(array $keys): bool
    {
        array_map($this->deleteItem(...), $keys);
        return true;
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    #[Override]
    public function commit(): bool
    {
        return true;
    }
}
