<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use DateTimeImmutable;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Node;

/**
 * Sleeps until the start event's time, or waits for the `approved`
 * event that expires then, before the turn starts.
 */
final class WaitNode extends Node
{
    public function __invoke(WaitStartEvent $event, AgentState $state): AgentStartEvent
    {
        $at = new DateTimeImmutable("@{$event->at}");

        if ($event->mode === 'sleep') {
            $this->sleepUntil($at);
            $outcome = 'woke';
        } else {
            $payload = $this->awaitEvent('approved', $at);
            $outcome = $payload === null ? 'expired' : 'event ' . json_encode($payload);
        }

        return new AgentStartEvent([new UserMessage($outcome)]);
    }
}
