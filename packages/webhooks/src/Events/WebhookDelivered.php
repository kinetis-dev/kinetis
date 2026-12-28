<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Events;

/**
 * A delivery attempt was answered with a 2xx status. Dispatched once per
 * successful attempt; a receiver can still see the same webhook-id more
 * than once (an earlier attempt it answered too late, or a redelivered
 * job).
 */
final readonly class WebhookDelivered
{
    public function __construct(
        public string $endpointId,
        public string $messageId,
        public int $attempt,
        public int $status,
    ) {}
}
