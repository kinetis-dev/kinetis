<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting;

use Kinetis\Broadcasting\Driver\CentrifugoBroadcaster;
use Kinetis\Broadcasting\Driver\MercureBroadcaster;
use Kinetis\Broadcasting\Driver\PusherBroadcaster;
use Kinetis\Broadcasting\Exception\BroadcastingException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\RevoltHttpClient\Http;

/**
 * Declared via `extra.kinetis` and run by the framework ahead of the
 * application's own `bootstrap.php`. `BROADCAST_DRIVER` (default
 * `"null"`) selects {@see BroadcasterInterface}'s bound implementation:
 * `"null"` needs no other configuration; every other driver reads its own
 * keys through its `fromConfig()`. The application's
 * `bootstrap.php` runs after this and wins on either binding, the same
 * override shape every other `extra.kinetis` package already gives.
 *
 * {@see BroadcastChannelRegistry} is not bound here at all; it's
 * declared as this package's own `extra.kinetis` `discovery` class
 * instead, so the framework itself compiles, caches, and binds it before
 * this method ever runs (see `Kinetis\Cache\PluginDiscovery`).
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        // Built here, during register(): nothing below needs a binding
        // from another package's bootstrap (Http is self-contained), so
        // BROADCAST_DRIVER and the selected driver's required keys are
        // validated at worker boot, and a misconfiguration fails before
        // the first request rather than on the first broadcast.
        $driver = $config->string('BROADCAST_DRIVER', 'null');

        $broadcaster = match ($driver) {
            'null' => new NullBroadcaster(),
            'pusher' => PusherBroadcaster::fromConfig($config, new Http()),
            'mercure' => MercureBroadcaster::fromConfig($config, new Http()),
            'centrifugo' => CentrifugoBroadcaster::fromConfig($config, new Http()),
            default => throw BroadcastingException::unknownDriver($driver),
        };

        $app->instance(BroadcasterInterface::class, $broadcaster);
    }
}
