<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Kinetis\Events\Listener;
use Kinetis\Webhooks\Events\WebhookDelivered;
use Kinetis\Webhooks\Events\WebhookDeliveryFailed;
use RuntimeException;

final readonly class RecordingListener
{
    public function __construct(private EventLog $log) {}

    #[Listener]
    public function onDelivered(WebhookDelivered $event): void
    {
        $this->record($event);
    }

    #[Listener]
    public function onFailed(WebhookDeliveryFailed $event): void
    {
        $this->record($event);
    }

    private function record(object $event): void
    {
        $this->log->events[] = $event;

        if ($this->log->throw) {
            throw new RuntimeException('listener failed');
        }
    }
}
