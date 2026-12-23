<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Agent\AgentState;
use NeuronAI\Workflow\Node;

final class ForkNode extends Node
{
    public function __invoke(ForkStartEvent $event, AgentState $state): ResearchFork
    {
        return new ResearchFork($event->question);
    }
}
