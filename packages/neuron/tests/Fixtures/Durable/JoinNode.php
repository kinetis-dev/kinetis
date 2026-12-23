<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Node;

final class JoinNode extends Node
{
    public function __invoke(ResearchFork $fork, AgentState $state): AgentStartEvent
    {
        return new AgentStartEvent([
            new UserMessage("{$fork->question}: {$fork->getResult('left')} and {$fork->getResult('right')}"),
        ]);
    }
}
