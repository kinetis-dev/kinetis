<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache;

/**
 * A write a PSR-16 cache performs only when the key is absent, reporting
 * whether it wrote, in one operation.
 *
 * PSR-16 has no such operation, and building one from has() then set()
 * is not safe across processes: two callers can both find the key absent
 * before either one writes, so both believe they claimed it. A claim
 * checked that way is not exclusive, and the work it guards runs once
 * per caller that arrived in that gap.
 *
 * Implemented alongside CacheInterface by a backend that can do this;
 * kinetis/cache-redis does, through `SET NX`. Kinetis\Http\Middleware\IdempotencyMiddleware
 * records a request's outcome with it, so a run whose lock expired never
 * overwrites the outcome a later run recorded, and refuses a cache
 * without it.
 */
interface AtomicAddInterface
{
    /**
     * Stores $value under $key, expiring $ttlSeconds from now, only when
     * $key does not exist, and returns whether it did.
     *
     * Concurrent callers adding the same absent key each see a distinct
     * outcome: exactly one receives true, every other one receives false
     * and leaves the stored value untouched.
     */
    public function add(string $key, mixed $value, int $ttlSeconds): bool;
}
