<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use Kinetis\Neuron\Durable\DurableAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\AgentStartNode;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Executor\AsyncBranchRunner;

/**
 * Forks into two concurrent branches under AsyncBranchRunner, joins them
 * into the turn's question, and calls the effect tool.
 */
final class ForkingAgent extends Agent implements DurableAgent
{
    public function __construct(private readonly DurableHarness $harness)
    {
        parent::__construct();
        $this->setBranchRunner(new AsyncBranchRunner());
    }

    public function startEventFor(array $input): Event
    {
        return new ForkStartEvent((string) ($input['question'] ?? 'research'));
    }

    protected function provider(): AIProviderInterface
    {
        return $this->harness->provider();
    }

    protected function tools(): array
    {
        return [new EffectTool($this->harness)];
    }

    protected function entryNodes(): array
    {
        return [new ForkNode(), new LeftNode(), new RightNode(), new JoinNode(), new AgentStartNode()];
    }
}
