<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Agent\AgentState;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;

/**
 * One branch: a memoized step that suspends, so the two branches commit
 * to the run while both are in flight.
 */
final class RightNode extends Node
{
    public function __invoke(RightEvent $event, AgentState $state): StopEvent
    {
        $found = $this->memoize('look', static function (): string {
            $started = microtime(true);
            DurableHarness::pause(0.3);

            return 'right found ' . bin2hex(random_bytes(2)) . ' at ' . \sprintf('%.3f', $started);
        });

        return new StopEvent($found);
    }
}
