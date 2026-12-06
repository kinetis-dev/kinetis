<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Events\Listener;
use Kinetis\Events\ShouldQueue;

final readonly class QueuedParcelListener implements ShouldQueue
{
    public function __construct(private ParcelLog $log) {}

    #[Listener]
    public function notify(ParcelShipped $event): void
    {
        $this->log->entries[] = "queued-inline:{$event->parcelId}";
    }
}
