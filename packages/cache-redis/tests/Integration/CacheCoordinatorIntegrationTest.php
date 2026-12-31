<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache\Tests\Integration;

use Kinetis\SimpleCache\CacheCoordinator;
use Kinetis\SimpleCache\RedisSimpleCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Kinetis\Async\concurrently;

/**
 * CacheCoordinator over two RedisSimpleCache clients, each on its own
 * connection with its own coordinator: two workers sharing one Redis.
 *
 * Environment-gated: without REDIS_HOST these skip.
 */
final class CacheCoordinatorIntegrationTest extends TestCase
{
    private RedisSimpleCache $first;

    private RedisSimpleCache $second;

    protected function setUp(): void
    {
        $this->first = RedisLockIntegrationTest::connect();
        $this->second = RedisLockIntegrationTest::connect();
        $this->first->clear();
    }

    protected function tearDown(): void
    {
        if (isset($this->first, $this->second)) {
            $this->first->dispose();
            $this->second->dispose();
        }
    }

    public function test_lock_holders_on_two_workers_never_overlap(): void
    {
        $workers = [
            new CacheCoordinator($this->first, new NullLogger()),
            new CacheCoordinator($this->second, new NullLogger()),
        ];
        $active = 0;
        $maxActive = 0;
        $runs = 0;
        $critical = static function () use (&$active, &$maxActive, &$runs): null {
            ++$active;
            $maxActive = max($maxActive, $active);
            self::pause(0.05);
            --$active;
            ++$runs;

            return null;
        };
        $tasks = [];

        for ($i = 0; $i < 6; $i++) {
            $worker = $workers[$i % 2];
            $tasks[] = static fn (): null => $worker->lock('integration-job', 10, $critical, 5.0);
        }

        concurrently($tasks);

        self::assertSame(6, $runs);
        self::assertSame(1, $maxActive, 'two callers held the lock at once');
        self::assertFalse($this->first->has('lock.integration-job'), 'the last holder must release the lock');
    }

    public function test_remember_on_two_workers_computes_once(): void
    {
        $workers = [
            new CacheCoordinator($this->first, new NullLogger()),
            new CacheCoordinator($this->second, new NullLogger()),
        ];
        $computed = 0;
        $compute = static function () use (&$computed): array {
            ++$computed;
            self::pause(0.3);

            return ['total' => 42];
        };
        $tasks = [];

        for ($i = 0; $i < 6; $i++) {
            $worker = $workers[$i % 2];
            $tasks[] = static fn (): array => $worker->remember('integration-report', 60, $compute);
        }

        $values = concurrently($tasks);

        self::assertSame(1, $computed, 'the value was computed more than once across workers');
        self::assertSame(array_fill(0, 6, ['total' => 42]), $values);
        self::assertFalse($this->first->has('remember.integration-report'), 'the remember() lock must be released');
    }

    private static function pause(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static function () use ($suspension): void {
            $suspension->resume();
        });
        $suspension->suspend();
    }
}
