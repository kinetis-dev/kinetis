<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache\Tests\Integration;

use Kinetis\Config\Config;
use Kinetis\Redis\RoutedExecutor;
use Kinetis\SimpleCache\RedisSimpleCache;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * AtomicLockInterface against a real Redis: the NX acquisition, the
 * token-bound release script, and the expiry that frees a lock nobody
 * released.
 *
 * Environment-gated like RedisSimpleCacheIntegrationTest: without
 * REDIS_HOST there is nothing to talk to, so these skip.
 */
final class RedisLockIntegrationTest extends TestCase
{
    private RedisSimpleCache $cache;

    protected function setUp(): void
    {
        $this->cache = self::connect();
        $this->cache->clear();
    }

    public function test_acquire_takes_an_absent_key_and_refuses_a_held_one(): void
    {
        self::assertTrue($this->cache->acquireLock('lock.job', 'first', 60));
        self::assertFalse($this->cache->acquireLock('lock.job', 'second', 60));
        self::assertSame('first', $this->raw('lock.job'), 'the refused acquisition must leave the first token');
    }

    public function test_acquire_stores_the_token_raw_with_the_requested_expiry(): void
    {
        self::assertTrue($this->cache->acquireLock('lock.ttl', 'token-value', 30));

        self::assertSame('token-value', $this->raw('lock.ttl'));
        $ttl = $this->executor()->executeKeyed($this->physical('lock.ttl'), 'TTL', $this->physical('lock.ttl'));
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl, 'acquireLock() wrote the key without an expiry');
        self::assertLessThanOrEqual(30, $ttl);
    }

    public function test_release_with_another_token_returns_false_and_keeps_the_lock(): void
    {
        $this->cache->acquireLock('lock.job', 'holder', 60);

        self::assertFalse($this->cache->releaseLock('lock.job', 'stale-holder'));
        self::assertSame('holder', $this->raw('lock.job'));
    }

    public function test_release_with_the_holding_token_deletes_the_lock(): void
    {
        $this->cache->acquireLock('lock.job', 'holder', 60);

        self::assertTrue($this->cache->releaseLock('lock.job', 'holder'));
        self::assertNull($this->raw('lock.job'));
        self::assertTrue($this->cache->acquireLock('lock.job', 'next', 60), 'a released lock must be free');
    }

    public function test_release_of_an_absent_lock_returns_false(): void
    {
        self::assertFalse($this->cache->releaseLock('lock.never-taken', 'token'));
    }

    public function test_an_unreleased_lock_expires_on_its_own(): void
    {
        self::assertTrue($this->cache->acquireLock('lock.expiring', 'holder', 1));

        \sleep(2);

        self::assertTrue($this->cache->acquireLock('lock.expiring', 'next', 60), 'the lock outlived its TTL');
        self::assertFalse($this->cache->releaseLock('lock.expiring', 'holder'), 'the expired holder must not release the next holder');
        self::assertSame('next', $this->raw('lock.expiring'));
    }

    public function test_concurrent_acquisitions_of_one_absent_key_let_exactly_one_caller_hold_it(): void
    {
        $tasks = [];

        for ($i = 0; $i < 25; $i++) {
            $tasks[] = fn (): bool => $this->cache->acquireLock('lock.race', "holder-{$i}", 60);
        }

        $results = \Kinetis\Async\concurrently($tasks);
        $winners = \array_keys(\array_filter($results));

        self::assertCount(1, $winners, 'exactly one caller must hold the lock');
        self::assertSame("holder-{$winners[0]}", $this->raw('lock.race'));
    }

    public static function connect(string $namespace = 'default'): RedisSimpleCache
    {
        $host = \getenv('REDIS_HOST');

        if ($host === false || $host === '') {
            self::markTestSkipped('REDIS_HOST is not set; real-backend cache tests are environment-gated.');
        }

        $cache = RedisSimpleCache::fromConfig(new Config([
            'REDIS_HOST' => $host,
            'REDIS_PORT' => \getenv('REDIS_PORT') ?: '6379',
            'REDIS_CACHE_NAMESPACE' => $namespace,
        ]));

        self::assertNotNull($cache, 'fromConfig() returned null despite REDIS_HOST being set');

        return $cache;
    }

    private function raw(string $key): mixed
    {
        return $this->executor()->executeKeyed($this->physical($key), 'GET', $this->physical($key));
    }

    private function physical(string $key): string
    {
        $prefix = new ReflectionProperty(RedisSimpleCache::class, 'prefix')->getValue($this->cache);
        self::assertIsString($prefix);

        return $prefix . $key;
    }

    private function executor(): RoutedExecutor
    {
        $client = new ReflectionProperty(RedisSimpleCache::class, 'client')->getValue($this->cache);
        self::assertInstanceOf(RoutedExecutor::class, $client);

        return $client;
    }
}
