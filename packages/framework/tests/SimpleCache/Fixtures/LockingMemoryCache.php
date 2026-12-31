<?php

declare(strict_types=1);

namespace Kinetis\Tests\SimpleCache\Fixtures;

use DateInterval;
use Kinetis\SimpleCache\AtomicLockInterface;
use Kinetis\SimpleCache\Exception\CacheException;
use Psr\SimpleCache\CacheInterface;
use Revolt\EventLoop;
use RuntimeException;

/**
 * An in-memory cache with locks that behaves like a networked store
 * where CacheCoordinator can tell: every read suspends the caller for
 * one loop tick, as a round trip would, and values are stored
 * serialized, so a read returns a copy rather than the writer's object.
 */
final class LockingMemoryCache implements CacheInterface, AtomicLockInterface
{
    /** @var array<string, string> */
    private array $entries = [];

    /** @var array<string, string> */
    public array $locks = [];

    public int $gets = 0;

    public bool $setResult = true;

    public bool $setThrows = false;

    public ?bool $releaseResult = null;

    public bool $releaseThrows = false;

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        ++$this->gets;
        $suspension = EventLoop::getSuspension();
        EventLoop::defer(static function () use ($suspension): void {
            $suspension->resume();
        });
        $suspension->suspend();

        return array_key_exists($key, $this->entries) ? unserialize($this->entries[$key]) : $default;
    }

    #[\Override]
    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        if ($this->setThrows) {
            throw CacheException::forOperation('set', new RuntimeException('connection reset'));
        }

        if (!$this->setResult) {
            return false;
        }

        $this->entries[$key] = serialize($value);

        return true;
    }

    #[\Override]
    public function acquireLock(string $key, string $token, int $ttlSeconds): bool
    {
        if (isset($this->locks[$key])) {
            return false;
        }

        $this->locks[$key] = $token;

        return true;
    }

    #[\Override]
    public function releaseLock(string $key, string $token): bool
    {
        if ($this->releaseThrows) {
            throw CacheException::forOperation('releaseLock', new RuntimeException('connection reset'));
        }

        if ($this->releaseResult !== null) {
            return $this->releaseResult;
        }

        if (($this->locks[$key] ?? null) !== $token) {
            return false;
        }

        unset($this->locks[$key]);

        return true;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        unset($this->entries[$key]);

        return true;
    }

    #[\Override]
    public function clear(): bool
    {
        $this->entries = [];

        return true;
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * @param iterable<string, mixed> $values
     */
    #[\Override]
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }

        return true;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->entries);
    }
}
