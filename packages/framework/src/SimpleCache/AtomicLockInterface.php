<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache;

/**
 * An expiring lock a PSR-16 cache can take and release in one operation
 * each, with the release bound to the token that took it.
 *
 * Building one from add() then delete() is not safe: a holder whose lock
 * expired while it worked deletes the key a later holder now owns, so a
 * third caller acquires it while the second still runs. Releasing only
 * when the stored token is the caller's own closes that gap, which needs
 * the compare and the delete to be one operation.
 *
 * Implemented alongside CacheInterface by a backend that can do this;
 * kinetis/cache-redis does, through `SET NX EX` and a Lua script.
 * {@see CacheCoordinator} requires it for lock() and uses it, when
 * present, to keep remember() computing once across workers.
 * Kinetis\Http\Middleware\IdempotencyMiddleware requires it to run one
 * request per Idempotency-Key at a time.
 */
interface AtomicLockInterface
{
    /**
     * Stores $token under $key, expiring $ttlSeconds from now, only when
     * $key does not exist, and returns whether this call stored it.
     *
     * Concurrent callers acquiring the same absent key each see a
     * distinct outcome: exactly one receives true, every other one
     * receives false and leaves the stored token untouched.
     */
    public function acquireLock(string $key, string $token, int $ttlSeconds): bool;

    /**
     * Deletes $key only when it holds exactly $token, and returns whether
     * it did.
     *
     * False means the key was absent (the lock expired) or holds another
     * token (it expired and another caller acquired it); that holder's
     * lock is left untouched. The compare and the delete are one
     * operation, so no acquisition can land between them.
     */
    public function releaseLock(string $key, string $token): bool;
}
