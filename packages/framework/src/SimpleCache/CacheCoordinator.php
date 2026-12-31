<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache;

use DateInterval;
use InvalidArgumentException;
use Kinetis\Logging\SafeLogger;
use Kinetis\SimpleCache\Exception\LockTimeoutException;
use Kinetis\SimpleCache\Exception\SimpleCacheUnavailableException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * Computes a cached value once per expiry rather than once per caller,
 * and runs a callback under an expiring lock, over the bound
 * CacheInterface.
 *
 * `AppScope::boot()` registers one shared instance, because the map of
 * keys being computed in this worker lives here: an autowired copy per
 * resolution would share nothing.
 *
 * Waits suspend through Revolt rather than `Fiber::suspend()`, so they
 * also work on the main Fiber, where PHP-FPM and FrankenPHP run
 * handlers.
 */
final class CacheCoordinator
{
    /**
     * How long remember()'s cross-worker lock lives, and how long another
     * worker waits for its holder's value before computing without it.
     */
    private const int REMEMBER_LOCK_SECONDS = 10;

    private const float REMEMBER_WAIT_SECONDS = 10.0;

    private const int POLL_MIN_MILLISECONDS = 50;

    private const int POLL_MAX_MILLISECONDS = 150;

    /**
     * The get() default that tells a miss from a cached null.
     */
    private readonly object $miss;

    /**
     * Keys this worker is computing, each with the Fibers waiting for
     * it. Only a wake-up passes through here, never a value or an
     * exception: those belong to the request that produced them.
     *
     * @var array<string, list<Suspension<null>>>
     */
    private array $computing = [];

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
        $this->miss = new \stdClass();
    }

    /**
     * Returns $key's cached value, or computes it with $compute, stores it
     * for $ttl and returns it. A cached null is a hit.
     *
     * Within this worker, one caller computes a missing key while the
     * others wait and then read the stored value. When the cache
     * implements AtomicLockInterface, a lock keeps other workers from
     * computing it too: a worker that cannot take it polls for the
     * value, retrying the lock, for up to 10 s and then computes it
     * without the lock. An exception from $compute propagates and
     * nothing is stored; a failed store is logged and the value still
     * returned.
     *
     * @template T
     * @param callable(): T $compute
     * @return T
     *
     * @throws CacheException the cache read or lock acquisition failed
     */
    public function remember(string $key, null|int|DateInterval $ttl, callable $compute): mixed
    {
        if ($this->cache instanceof NullSimpleCache) {
            return $compute();
        }

        while (true) {
            $value = $this->cache->get($key, $this->miss);

            if ($value !== $this->miss) {
                /** @var T */
                return $value;
            }

            if (!isset($this->computing[$key])) {
                return $this->lead($key, $ttl, $compute);
            }

            /** @var Suspension<null> $suspension */
            $suspension = EventLoop::getSuspension();
            $this->computing[$key][] = $suspension;
            $suspension->suspend();
        }
    }

    /**
     * Runs $callback while holding the lock $name for at most $ttlSeconds,
     * and returns its result.
     *
     * A held lock is retried until $waitSeconds have passed, then
     * LockTimeoutException is thrown; 0 tries once. The lock is advisory:
     * it expires after $ttlSeconds whether or not $callback has finished,
     * and is never renewed. Releasing a lock that expired or passed to
     * another holder is logged and leaves that holder's lock alone.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     *
     * @throws LockTimeoutException the lock stayed held for $waitSeconds
     * @throws SimpleCacheUnavailableException the bound cache cannot hold locks
     * @throws InvalidArgumentException $ttlSeconds below 1 or a negative $waitSeconds
     */
    public function lock(string $name, int $ttlSeconds, callable $callback, float $waitSeconds = 0.0): mixed
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException("A lock TTL must be at least 1 second, got {$ttlSeconds}.");
        }

        if (!($waitSeconds >= 0.0) || is_infinite($waitSeconds)) {
            throw new InvalidArgumentException("A lock wait must be a finite, non-negative number of seconds, got {$waitSeconds}.");
        }

        $cache = $this->cache;

        if (!$cache instanceof AtomicLockInterface) {
            throw SimpleCacheUnavailableException::withoutLocks($cache::class);
        }

        $key = "lock.{$name}";
        $token = self::token();
        $deadline = hrtime(true) + (int) ($waitSeconds * 1e9);

        while (!$cache->acquireLock($key, $token, $ttlSeconds)) {
            $remaining = ($deadline - hrtime(true)) / 1e9;

            if ($remaining <= 0) {
                throw LockTimeoutException::forLock($name, $waitSeconds);
            }

            self::pause($remaining);
        }

        try {
            return $callback();
        } finally {
            $this->release($cache, $key, $token, ['lock' => $name]);
        }
    }

    /**
     * Computes $key as this worker's one caller doing so, and wakes every
     * Fiber that waited for it however that ends. Each re-reads the cache
     * itself, so a failed computation makes the first of them the next
     * one to compute.
     *
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    private function lead(string $key, null|int|DateInterval $ttl, callable $compute): mixed
    {
        $this->computing[$key] = [];

        try {
            $cache = $this->cache;

            return $cache instanceof AtomicLockInterface
                ? $this->computeAcrossWorkers($cache, $key, $ttl, $compute)
                : $this->computeAndStore($key, $ttl, $compute);
        } finally {
            // Waiters appended while $compute suspended this Fiber.
            /** @var list<Suspension<null>> $waiting */
            $waiting = $this->computing[$key];
            unset($this->computing[$key]);

            foreach ($waiting as $suspension) {
                $suspension->resume();
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    private function computeAcrossWorkers(AtomicLockInterface&CacheInterface $cache, string $key, null|int|DateInterval $ttl, callable $compute): mixed
    {
        $lock = "remember.{$key}";
        $token = self::token();
        $deadline = hrtime(true) + (int) (self::REMEMBER_WAIT_SECONDS * 1e9);

        // A holder that fails or stores nothing releases early, so each
        // poll that misses tries the lock again.
        while (!$cache->acquireLock($lock, $token, self::REMEMBER_LOCK_SECONDS)) {
            $remaining = ($deadline - hrtime(true)) / 1e9;

            if ($remaining <= 0) {
                // The holder is slow or gone: serving the value matters
                // more than computing it only once.
                return $this->computeAndStore($key, $ttl, $compute);
            }

            self::pause($remaining);
            $value = $cache->get($key, $this->miss);

            if ($value !== $this->miss) {
                /** @var T */
                return $value;
            }
        }

        try {
            // Another worker may have stored it between this worker's
            // miss and the acquisition.
            $value = $cache->get($key, $this->miss);

            if ($value !== $this->miss) {
                /** @var T */
                return $value;
            }

            return $this->computeAndStore($key, $ttl, $compute);
        } finally {
            $this->release($cache, $lock, $token, []);
        }
    }

    /**
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    private function computeAndStore(string $key, null|int|DateInterval $ttl, callable $compute): mixed
    {
        $value = $compute();

        try {
            if (!$this->cache->set($key, $value, $ttl)) {
                SafeLogger::log($this->logger, LogLevel::WARNING, 'A remembered value was computed but the cache did not store it.');
            }
        } catch (CacheException $e) {
            SafeLogger::log($this->logger, LogLevel::WARNING, 'A remembered value was computed but could not be stored: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        return $value;
    }

    /**
     * Never replaces the outcome of the work the lock guarded. The
     * remember() lock is logged without its name, which embeds a cache
     * key that can be a session identifier or a token hash.
     *
     * @param array<string, string> $context
     */
    private function release(AtomicLockInterface $cache, string $key, string $token, array $context): void
    {
        $subject = isset($context['lock']) ? 'Lock "{lock}"' : 'A remember() lock';

        try {
            if (!$cache->releaseLock($key, $token)) {
                SafeLogger::log($this->logger, LogLevel::WARNING, "{$subject} expired or passed to another holder before it was released.", $context);
            }
        } catch (CacheException $e) {
            SafeLogger::log($this->logger, LogLevel::WARNING, "{$subject} could not be released: {message}", [
                ...$context,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Suspends for a jittered 50 to 150 ms, never past $remaining seconds.
     */
    private static function pause(float $remaining): void
    {
        $seconds = min(random_int(self::POLL_MIN_MILLISECONDS, self::POLL_MAX_MILLISECONDS) / 1000, $remaining);

        /** @var Suspension<null> $suspension */
        $suspension = EventLoop::getSuspension();
        $timer = EventLoop::delay($seconds, static function () use ($suspension): void {
            $suspension->resume();
        });

        try {
            $suspension->suspend();
        } finally {
            EventLoop::cancel($timer);
        }
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(16));
    }
}
