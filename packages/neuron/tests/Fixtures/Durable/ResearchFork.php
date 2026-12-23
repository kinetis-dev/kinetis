<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Workflow\Events\ParallelEvent;

final class ResearchFork extends ParallelEvent
{
    public function __construct(public readonly string $question)
    {
        parent::__construct(['left' => new LeftEvent(), 'right' => new RightEvent()]);
    }
}
