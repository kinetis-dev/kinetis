<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

use Kinetis\Events\Listener;
use RuntimeException;

/** Two in-process listeners; the first one throws, the second records. */
final readonly class ParcelListeners
{
    public function __construct(private ParcelLog $log) {}

    #[Listener(priority: 90)]
    public function failing(ParcelShipped $event): never
    {
        $this->log->entries[] = "failing:{$event->parcelId}";

        throw new RuntimeException('The label printer is offline.');
    }

    #[Listener]
    public function recording(ParcelShipped $event): void
    {
        $this->log->entries[] = "recording:{$event->parcelId}";
    }
}
