<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use Kinetis\Events\Listener;
use Kinetis\Events\ShouldQueue;

/** Queued; the tests count its job rows. */
final readonly class QueuedOrderListener implements ShouldQueue
{
    #[Listener]
    public function placed(OrderPlaced $event): void {}

    #[Listener]
    public function shipped(OrderShipped $event): void {}

    #[Listener]
    public function addressed(OrderAddressed $event): void {}
}
