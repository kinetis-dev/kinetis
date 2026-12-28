<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;

/**
 * Declared via `extra.kinetis`: binds the one WebhookDelivery the process
 * sends through, built from WEBHOOKS_TIMEOUT_SECONDS and
 * WEBHOOKS_ALLOW_PRIVATE_NETWORKS, so a bad value fails at boot rather
 * than in the first delivery. The application binds WebhookEndpoints
 * itself; the application's own `bootstrap.php` runs after this and
 * still wins on either binding.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $app->instance(WebhookDelivery::class, WebhookDelivery::fromConfig($config));
    }
}
