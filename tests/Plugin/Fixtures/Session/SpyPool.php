<?php

namespace Touch\Tests\Plugin\Fixtures\Session;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

/**
 * A pool (by default an ArrayAdapter) that can be made to fail, and that keeps the keys it was asked for. It
 * validates every key: ArrayAdapter does it with assert(), which does nothing with zend.assertions off.
 */
final class SpyPool implements CacheItemPoolInterface
{
    /** @var list<string> */
    public array $keys = [];

    public bool $saveFails = false;

    public bool $deleteFails = false;

    public bool $getThrows = false;

    /** getItem() answers a miss whatever the pool has, as symfony/cache does when a read fails. */
    public bool $getMisses = false;

    public function __construct(public readonly CacheItemPoolInterface $pool = new ArrayAdapter()) {}

    public function getItem(string $key): CacheItemInterface
    {
        if ($this->getThrows) {
            throw new RuntimeException('Connection refused');
        }

        $item = $this->pool->getItem($this->key($key));

        return $this->getMisses ? (new ArrayAdapter())->getItem($key) : $item;
    }

    public function getItems(array $keys = []): iterable
    {
        return $this->pool->getItems(array_map($this->key(...), $keys));
    }

    public function hasItem(string $key): bool
    {
        return $this->pool->hasItem($this->key($key));
    }

    public function clear(): bool
    {
        return $this->pool->clear();
    }

    public function deleteItem(string $key): bool
    {
        $key = $this->key($key);

        return !$this->deleteFails && $this->pool->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->pool->deleteItems(array_map($this->key(...), $keys));
    }

    public function save(CacheItemInterface $item): bool
    {
        return !$this->saveFails && $this->pool->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->pool->commit();
    }

    private function key(string $key): string
    {
        $this->keys[] = $key;

        return CacheItem::validateKey($key);
    }
}
