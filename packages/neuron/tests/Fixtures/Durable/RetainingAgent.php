<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use Kinetis\Neuron\Durable\DurableAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Events\Event;

/**
 * Answers once and keeps its completion until it is acknowledged.
 */
final class RetainingAgent extends Agent implements DurableAgent
{
    public function __construct(private readonly DurableHarness $harness)
    {
        parent::__construct();
        $this->retainCompletionUntilAcknowledged();
    }

    public function startEventFor(array $input): Event
    {
        return new AgentStartEvent([new UserMessage((string) ($input['question'] ?? 'go'))]);
    }

    protected function provider(): AIProviderInterface
    {
        return $this->harness->provider();
    }
}
