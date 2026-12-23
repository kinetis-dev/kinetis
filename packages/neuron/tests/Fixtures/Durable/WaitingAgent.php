<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use Kinetis\Neuron\Durable\DurableAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\AgentStartNode;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Events\Event;

/**
 * Suspends on a timer or an expiring event wait before it asks the
 * provider anything.
 */
final class WaitingAgent extends Agent implements DurableAgent
{
    public function __construct(private readonly DurableHarness $harness)
    {
        parent::__construct();
    }

    public function startEventFor(array $input): Event
    {
        return new WaitStartEvent($input['mode'] === 'sleep' ? 'sleep' : 'event', (int) $input['at']);
    }

    protected function provider(): AIProviderInterface
    {
        return $this->harness->provider();
    }

    protected function entryNodes(): array
    {
        return [new WaitNode(), new AgentStartNode()];
    }
}
