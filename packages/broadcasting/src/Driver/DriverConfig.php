<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Driver;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\RevoltHttpClient\Http;

/**
 * Configuration checks shared by the broadcaster drivers.
 *
 * @internal
 */
final class DriverConfig
{
    /**
     * The client with the connection's BROADCAST_TIMEOUT applied.
     */
    public static function timedHttp(Config $config, Http $http, string $connection): Http
    {
        $timeoutKey = Config::scopedKey('BROADCAST_TIMEOUT', $connection);
        $timeout = $config->float($timeoutKey, Http::DEFAULT_TIMEOUT_SECONDS);

        if ($timeout <= 0.0) {
            throw new InvalidArgumentException("{$timeoutKey} must be a number of seconds above zero, got {$timeout}.");
        }

        return $http->withTimeout($timeout);
    }

    /**
     * The connection's token lifetime in seconds under the given key.
     */
    public static function tokenTtl(Config $config, string $key, string $connection, int $default): int
    {
        $ttlKey = Config::scopedKey($key, $connection);
        $ttl = $config->int($ttlKey, $default);

        if ($ttl <= 0) {
            throw new InvalidArgumentException("{$ttlKey} must be a number of seconds above zero, got {$ttl}.");
        }

        return $ttl;
    }
}
