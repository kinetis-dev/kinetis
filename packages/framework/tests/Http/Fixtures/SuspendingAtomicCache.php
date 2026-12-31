<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use DateInterval;
use Kinetis\SimpleCache\AtomicAddInterface;
use Kinetis\SimpleCache\AtomicLockInterface;
use Kinetis\SimpleCache\Exception\CacheException;
use Kinetis\Tests\Fixtures\InMemorySimpleCache;
use Psr\SimpleCache\CacheInterface;
use Revolt\EventLoop;
use RuntimeException;

/**
 * An InMemorySimpleCache that suspends the calling Fiber before every
 * operation, the way a network round trip does, so two Fibers can
 * interleave between one caller's has() and its set(). Each operation is
 * still applied in one step once it resumes, which keeps add() and the
 * lock operations atomic exactly as Redis `SET NX` and a Lua script are.
 *
 * An operation named in $failing throws the CacheException a real
 * backend's transport failure arrives as.
 */
final class SuspendingAtomicCache implements CacheInterface, AtomicAddInterface, AtomicLockInterface
{
    public readonly InMemorySimpleCache $inner;

    /** @var list<string> */
    public array $failing = [];

    /** @var list<string> every operation in call order */
    public array $calls = [];

    public function __construct()
    {
        $this->inner = new InMemorySimpleCache();
    }

    #[\Override]
    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        $this->roundTrip('add');

        return $this->inner->add($key, $value, $ttlSeconds);
    }

    #[\Override]
    public function acquireLock(string $key, string $token, int $ttlSeconds): bool
    {
        $this->roundTrip('acquireLock');

        return $this->inner->acquireLock($key, $token, $ttlSeconds);
    }

    #[\Override]
    public function releaseLock(string $key, string $token): bool
    {
        $this->roundTrip('releaseLock');

        return $this->inner->releaseLock($key, $token);
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $this->roundTrip('get');

        return $this->inner->get($key, $default);
    }

    #[\Override]
    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->roundTrip('set');

        return $this->inner->set($key, $value, $ttl);
    }

    #[\Override]
    public function delete(string $key): bool
    {
        $this->roundTrip('delete');

        return $this->inner->delete($key);
    }

    #[\Override]
    public function clear(): bool
    {
        $this->roundTrip('clear');

        return $this->inner->clear();
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $this->roundTrip('getMultiple');

        return $this->inner->getMultiple($keys, $default);
    }

    /**
     * @param iterable<string, mixed> $values
     */
    #[\Override]
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $this->roundTrip('setMultiple');

        return $this->inner->setMultiple($values, $ttl);
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $this->roundTrip('deleteMultiple');

        return $this->inner->deleteMultiple($keys);
    }

    #[\Override]
    public function has(string $key): bool
    {
        $this->roundTrip('has');

        return $this->inner->has($key);
    }

    private function roundTrip(string $operation): void
    {
        $this->calls[] = $operation;
        $suspension = EventLoop::getSuspension();
        EventLoop::defer(static fn (): null => $suspension->resume());
        $suspension->suspend();

        if (in_array($operation, $this->failing, true)) {
            throw CacheException::forOperation($operation, new RuntimeException('connection reset'));
        }
    }
}
