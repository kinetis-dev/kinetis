<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware\Exception;

use RuntimeException;

final class IdempotencyUnavailableException extends RuntimeException
{
    public static function nullCache(): self
    {
        return new self(
            'IdempotencyMiddleware requires a real cache: NullSimpleCache never stores anything, so every '
            . 'retry would run the handler again while the Idempotency-Key header appeared to be honoured. '
            . 'Configure Redis (REDIS_URL/REDIS_HOST) or pass another PSR-16 CacheInterface implementation.',
        );
    }

    public static function notAtomic(): self
    {
        return new self(
            'IdempotencyMiddleware requires a cache implementing both Kinetis\SimpleCache\AtomicLockInterface '
            . 'and Kinetis\SimpleCache\AtomicAddInterface: locking a key or recording its outcome by checking '
            . 'for it and then writing it is not safe across processes, and lets concurrent retries of one '
            . 'request all run the handler. Install kinetis/cache-redis for a Redis-backed cache that '
            . 'implements both.',
        );
    }
}
