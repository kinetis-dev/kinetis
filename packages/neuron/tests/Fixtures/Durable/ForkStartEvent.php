<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Workflow\Events\Event;

final class ForkStartEvent implements Event
{
    public function __construct(public readonly string $question) {}
}
