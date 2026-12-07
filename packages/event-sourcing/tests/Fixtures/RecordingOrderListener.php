<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use Kinetis\Events\Listener;

/** In-process; a test binds one instance and reads what it received. */
final class RecordingOrderListener
{
    /** @var list<object> */
    public array $received = [];

    #[Listener]
    public function placed(OrderPlaced $event): void
    {
        $this->received[] = $event;
    }

    #[Listener]
    public function shipped(OrderShipped $event): void
    {
        $this->received[] = $event;
    }
}
