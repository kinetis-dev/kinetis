<?php

declare(strict_types=1);

namespace Kinetis\Tests\SimpleCache;

use InvalidArgumentException;
use Kinetis\SimpleCache\CacheCoordinator;
use Kinetis\SimpleCache\Exception\LockTimeoutException;
use Kinetis\SimpleCache\Exception\SimpleCacheUnavailableException;
use Kinetis\SimpleCache\NullSimpleCache;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Fixtures\NonAtomicCache;
use Kinetis\Tests\Fixtures\ThrowingLogger;
use Kinetis\Tests\SimpleCache\Fixtures\LockingMemoryCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Revolt\EventLoop;
use RuntimeException;
use stdClass;

use function Kinetis\Async\concurrently;

final class CacheCoordinatorTest extends TestCase
{
    private LockingMemoryCache $cache;

    private InMemoryLogger $logger;

    private CacheCoordinator $coordinator;

    protected function setUp(): void
    {
        $this->cache = new LockingMemoryCache();
        $this->logger = new InMemoryLogger();
        $this->coordinator = new CacheCoordinator($this->cache, $this->logger);
    }

    public function test_remember_returns_a_cached_value_without_computing(): void
    {
        $this->cache->set('report', 'cached');

        $value = $this->coordinator->remember('report', 60, static fn (): string => self::fail('computed on a hit'));

        self::assertSame('cached', $value);
    }

    public function test_remember_computes_a_miss_stores_it_and_returns_it(): void
    {
        $value = $this->coordinator->remember('report', 60, static fn (): string => 'fresh');

        self::assertSame('fresh', $value);
        self::assertSame('fresh', $this->cache->get('report'));
        self::assertSame([], $this->cache->locks, 'the cross-worker lock must be released');
    }

    public function test_remember_treats_a_cached_null_as_a_hit(): void
    {
        $this->cache->set('nothing', null);

        $value = $this->coordinator->remember('nothing', 60, static fn (): string => self::fail('computed a cached null'));

        self::assertNull($value);
    }

    public function test_an_exception_from_compute_propagates_and_nothing_is_stored(): void
    {
        try {
            $this->coordinator->remember('report', 60, static fn (): never => throw new RuntimeException('backend down'));
            self::fail('remember() swallowed the exception');
        } catch (RuntimeException $e) {
            self::assertSame('backend down', $e->getMessage());
        }

        self::assertFalse($this->cache->has('report'));
        self::assertSame([], $this->cache->locks, 'the cross-worker lock must be released');
        self::assertSame('second', $this->coordinator->remember('report', 60, static fn (): string => 'second'));
    }

    /**
     * The waiter is woken, not handed the leader's value: it reads the
     * store itself, so it holds its own copy of the object rather than
     * the instance the leader's request built.
     */
    public function test_fibers_missing_one_key_compute_it_once_and_each_read_their_own_copy(): void
    {
        $computed = 0;
        $compute = static function () use (&$computed): stdClass {
            ++$computed;
            self::tick();

            $value = new stdClass();
            $value->total = 42;

            return $value;
        };

        [$leader, $waiter] = concurrently([
            fn (): stdClass => $this->coordinator->remember('report', 60, $compute),
            fn (): stdClass => $this->coordinator->remember('report', 60, $compute),
        ]);

        self::assertSame(1, $computed);
        self::assertSame(42, $leader->total);
        self::assertSame(42, $waiter->total);
        self::assertNotSame($leader, $waiter, 'the waiter must read the store, not receive the leader\'s object');
        self::assertSame(4, $this->cache->gets, 'two misses, the leader\'s locked re-check, and the waiter\'s re-read');
    }

    public function test_a_store_without_locks_still_computes_once_per_worker(): void
    {
        $coordinator = new CacheCoordinator(new NonAtomicCache(), $this->logger);
        $computed = 0;
        $compute = static function () use (&$computed): string {
            ++$computed;
            self::tick();

            return 'value';
        };

        $values = concurrently([
            static fn (): string => $coordinator->remember('report', 60, $compute),
            static fn (): string => $coordinator->remember('report', 60, $compute),
            static fn (): string => $coordinator->remember('report', 60, $compute),
        ]);

        self::assertSame(1, $computed);
        self::assertSame(['value', 'value', 'value'], $values);
    }

    public function test_a_waiter_computes_itself_when_the_leader_fails_and_never_sees_its_exception(): void
    {
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;
            self::tick();

            if ($calls === 1) {
                throw new RuntimeException('leader failed');
            }

            return 'from the waiter';
        };

        [$leader, $waiter] = concurrently([
            function () use ($compute): string {
                try {
                    return $this->coordinator->remember('report', 60, $compute);
                } catch (RuntimeException $e) {
                    return $e->getMessage();
                }
            },
            fn (): string => $this->coordinator->remember('report', 60, $compute),
        ]);

        self::assertSame('leader failed', $leader);
        self::assertSame('from the waiter', $waiter);
        self::assertSame(2, $calls);
        self::assertSame('from the waiter', $this->cache->get('report'));
    }

    /**
     * PHP-FPM and FrankenPHP run handlers on the main Fiber, where a bare
     * Fiber::suspend() throws FiberError. Another worker holds the
     * remember() lock here, so this caller has to wait for its value.
     */
    public function test_remember_waits_for_another_workers_value_on_the_main_fiber(): void
    {
        $this->cache->locks['remember.report'] = 'other-worker';
        EventLoop::delay(0.2, function (): void {
            $this->cache->set('report', 'from the other worker');
        });

        $value = $this->coordinator->remember('report', 60, static fn (): string => self::fail('computed while another worker held the lock'));

        self::assertSame('from the other worker', $value);
    }

    /**
     * Another worker's holder fails and releases the lock without
     * storing anything; this caller takes it on its next poll instead of
     * waiting out the 10-second deadline.
     */
    public function test_remember_takes_a_lock_its_holder_released_without_a_value(): void
    {
        self::assertTrue($this->cache->acquireLock('remember.report', 'other-worker', 10));
        EventLoop::delay(0.2, function (): void {
            self::assertTrue($this->cache->releaseLock('remember.report', 'other-worker'));
        });
        $computed = 0;
        $compute = static function () use (&$computed): string {
            ++$computed;

            return 'fresh';
        };

        $started = hrtime(true);
        $value = $this->coordinator->remember('report', 60, $compute);
        $elapsed = (hrtime(true) - $started) / 1e9;

        self::assertSame('fresh', $value);
        self::assertSame(1, $computed);
        self::assertLessThan(2.0, $elapsed, 'waited for the deadline instead of retrying the released lock');
        self::assertSame([], $this->cache->locks);
    }

    public function test_a_store_that_refuses_the_value_is_logged_and_the_value_still_returned(): void
    {
        $this->cache->setResult = false;

        self::assertSame('fresh', $this->coordinator->remember('report', 60, static fn (): string => 'fresh'));
        self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level'] ?? null);
    }

    public function test_a_store_that_fails_is_logged_and_the_value_still_returned(): void
    {
        $this->cache->setThrows = true;

        self::assertSame('fresh', $this->coordinator->remember('report', 60, static fn (): string => 'fresh'));
        self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level'] ?? null);
        self::assertStringContainsString('connection reset', (string) ($this->logger->records[0]['context']['message'] ?? ''));
    }

    public function test_a_throwing_logger_does_not_replace_the_remembered_value(): void
    {
        $this->cache->setResult = false;
        $coordinator = new CacheCoordinator($this->cache, new ThrowingLogger());

        self::assertSame('fresh', $coordinator->remember('report', 60, static fn (): string => 'fresh'));
    }

    public function test_remember_on_the_null_cache_just_computes(): void
    {
        $coordinator = new CacheCoordinator(new NullSimpleCache(), $this->logger);
        $computed = 0;
        $compute = static function () use (&$computed): int {
            return ++$computed;
        };

        self::assertSame(1, $coordinator->remember('report', 60, $compute));
        self::assertSame(2, $coordinator->remember('report', 60, $compute));
    }

    public function test_lock_runs_the_callback_under_the_lock_and_releases_it(): void
    {
        $result = $this->coordinator->lock('nightly', 30, function (): string {
            self::assertArrayHasKey('lock.nightly', $this->cache->locks);

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame([], $this->cache->locks);
    }

    public function test_lock_releases_when_the_callback_throws(): void
    {
        try {
            $this->coordinator->lock('nightly', 30, static fn (): never => throw new RuntimeException('job failed'));
            self::fail('lock() swallowed the exception');
        } catch (RuntimeException $e) {
            self::assertSame('job failed', $e->getMessage());
        }

        self::assertSame([], $this->cache->locks);
    }

    public function test_a_held_lock_times_out_without_running_the_callback(): void
    {
        $this->cache->locks['lock.nightly'] = 'other-holder';
        $started = hrtime(true);

        try {
            $this->coordinator->lock('nightly', 30, static fn (): never => self::fail('ran under a held lock'), 0.3);
            self::fail('lock() did not time out');
        } catch (LockTimeoutException $e) {
            self::assertStringContainsString('"nightly"', $e->getMessage());
        }

        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThanOrEqual(0.29, $elapsed, 'lock() gave up before the wait ended');
        self::assertLessThan(1.0, $elapsed, 'lock() waited past the deadline');
        self::assertSame('other-holder', $this->cache->locks['lock.nightly']);
    }

    public function test_a_zero_wait_tries_once(): void
    {
        $this->cache->locks['lock.nightly'] = 'other-holder';

        $this->expectException(LockTimeoutException::class);
        $this->coordinator->lock('nightly', 30, static fn (): never => self::fail('ran under a held lock'));
    }

    public function test_a_lock_released_during_the_wait_is_acquired_on_the_main_fiber(): void
    {
        $this->cache->locks['lock.nightly'] = 'other-holder';
        EventLoop::delay(0.2, function (): void {
            unset($this->cache->locks['lock.nightly']);
        });

        self::assertSame('ran', $this->coordinator->lock('nightly', 30, static fn (): string => 'ran', 2.0));
    }

    public function test_a_lock_lost_before_release_is_logged_and_the_result_returned(): void
    {
        $this->cache->releaseResult = false;

        self::assertSame('done', $this->coordinator->lock('nightly', 30, static fn (): string => 'done'));
        self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level'] ?? null);
        self::assertSame('nightly', $this->logger->records[0]['context']['lock'] ?? null);
    }

    public function test_a_failed_release_never_replaces_the_callbacks_exception(): void
    {
        $this->cache->releaseThrows = true;

        try {
            $this->coordinator->lock('nightly', 30, static fn (): never => throw new RuntimeException('job failed'));
            self::fail('lock() swallowed the exception');
        } catch (RuntimeException $e) {
            self::assertSame('job failed', $e->getMessage());
        }

        self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level'] ?? null);
        self::assertSame('nightly', $this->logger->records[0]['context']['lock'] ?? null);
    }

    public function test_lock_on_a_store_without_locks_throws_at_the_call(): void
    {
        $coordinator = new CacheCoordinator(new NonAtomicCache(), $this->logger);

        $this->expectException(SimpleCacheUnavailableException::class);
        $this->expectExceptionMessage('AtomicLockInterface');
        $coordinator->lock('nightly', 30, static fn (): never => self::fail('ran without a lock'));
    }

    public function test_lock_on_the_null_cache_throws_at_the_call(): void
    {
        $coordinator = new CacheCoordinator(new NullSimpleCache(), $this->logger);

        $this->expectException(SimpleCacheUnavailableException::class);
        $coordinator->lock('nightly', 30, static fn (): never => self::fail('ran without a lock'));
    }

    public function test_a_ttl_below_one_second_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->coordinator->lock('nightly', 0, static fn (): never => self::fail('ran with no TTL'));
    }

    public function test_a_negative_wait_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->coordinator->lock('nightly', 30, static fn (): never => self::fail('ran with a negative wait'), -1.0);
    }

    private static function tick(): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay(0.01, static function () use ($suspension): void {
            $suspension->resume();
        });
        $suspension->suspend();
    }
}
