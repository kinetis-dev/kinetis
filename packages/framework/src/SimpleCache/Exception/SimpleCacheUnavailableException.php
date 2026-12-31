<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache\Exception;

use RuntimeException;

final class SimpleCacheUnavailableException extends RuntimeException
{
    public static function missingDriverPackage(string $package): self
    {
        return new self("Redis is configured (REDIS_HOST/REDIS_URL/REDIS_CLUSTER) but no Redis driver is installed: install \"{$package}\" to enable it.");
    }

    public static function withoutLocks(string $cacheClass): self
    {
        return new self("The bound cache {$cacheClass} cannot hold locks: bind a cache implementing Kinetis\\SimpleCache\\AtomicLockInterface, such as kinetis/cache-redis with Redis configured.");
    }
}
