<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Workflow\Events\Event;

final class WaitStartEvent implements Event
{
    /**
     * @param 'sleep'|'event' $mode
     */
    public function __construct(
        public readonly string $mode,
        public readonly int $at,
    ) {}
}
