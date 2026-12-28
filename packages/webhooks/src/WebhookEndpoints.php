<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

/**
 * The application's webhook subscriptions, read at every delivery
 * attempt so a disabled endpoint or a rotated secret takes effect on the
 * next attempt rather than being frozen into the queued job.
 */
interface WebhookEndpoints
{
    /**
     * The endpoint as it stands now, or null when it was deleted or
     * disabled: the delivery is then dropped with nothing dispatched.
     */
    public function find(string $endpointId): ?WebhookEndpoint;

    /**
     * The endpoint answered 410 Gone: it asks to receive nothing more.
     * Disable it here so find() returns null from now on.
     */
    public function gone(string $endpointId): void;
}
