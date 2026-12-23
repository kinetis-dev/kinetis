<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use Kinetis\Neuron\Durable\DurableAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Agent\Observability\MessageSaved;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Events\Event;

/**
 * Asks the stub provider, which calls the effect tool once and then
 * answers.
 */
final class ToolAgent extends Agent implements DurableAgent
{
    public function __construct(private readonly DurableHarness $harness)
    {
        parent::__construct();
        $this->subscribe(MessageSaved::class, $harness->onMessageSaved(...));
    }

    public function startEventFor(array $input): Event
    {
        return new AgentStartEvent([new UserMessage((string) ($input['question'] ?? 'go'))]);
    }

    protected function provider(): AIProviderInterface
    {
        return $this->harness->provider();
    }

    protected function instructions(): string
    {
        return 'You are the durable-run fixture.';
    }

    protected function tools(): array
    {
        return [new EffectTool($this->harness)];
    }
}
