<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use NeuronAI\Workflow\Events\Event;

/**
 * A `NeuronAI\Agent\Agent` subclass that runs durably. A queue worker
 * resolves it from the job's request scope, so its provider and tools
 * arrive through its constructor, and drops it when the job ends.
 * {@see AgentRuns} gives it the durable persistence, serializer, message
 * store and lease before every run.
 */
interface DurableAgent
{
    /**
     * The start event of a run, built from the JSON input the request
     * passed to {@see AgentRuns::start()}. Usually an
     * `NeuronAI\Agent\Events\AgentStartEvent` carrying the user's message.
     *
     * @param array<array-key, mixed> $input
     */
    public function startEventFor(array $input): Event;
}
