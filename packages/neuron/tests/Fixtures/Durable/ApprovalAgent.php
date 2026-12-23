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
 * Like ToolAgent, with the effect tool behind a human approval.
 */
final class ApprovalAgent extends Agent implements DurableAgent
{
    public function __construct(private readonly DurableHarness $harness)
    {
        parent::__construct();
    }

    public function startEventFor(array $input): Event
    {
        return new AgentStartEvent([new UserMessage((string) ($input['question'] ?? 'go'))]);
    }

    protected function provider(): AIProviderInterface
    {
        return $this->harness->provider();
    }

    protected function tools(): array
    {
        return [new EffectTool($this->harness)->requireApproval()];
    }
}
