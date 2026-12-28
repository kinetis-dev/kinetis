<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Events;

/**
 * A webhook will not be delivered: the endpoint answered 410 Gone, the
 * SSRF guard refused its destination, or the last attempt failed.
 * $status is the last HTTP status received, null when no response
 * arrived.
 */
final readonly class WebhookDeliveryFailed
{
    public function __construct(
        public string $endpointId,
        public string $messageId,
        public int $attempt,
        public WebhookFailure $reason,
        public ?int $status,
    ) {}
}
