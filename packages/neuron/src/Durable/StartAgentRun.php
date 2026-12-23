<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use Kinetis\Container\RequestScope;
use Kinetis\Queue\Job;

/**
 * Ignites the run {@see AgentRuns::start()} reserved. A redelivered start
 * recovers that same run once its lease has expired, so completed steps,
 * provider answers and tool results are reused rather than repeated.
 */
final readonly class StartAgentRun implements Job
{
    /**
     * @param class-string<DurableAgent> $agentClass
     * @param array<array-key, mixed> $input
     */
    public function __construct(
        public string $agentClass,
        public string $workflowId,
        public string $runId,
        public array $input,
    ) {}

    public function handle(AgentRuns $runs, RequestScope $scope): void
    {
        $runs->execute($this, $scope);
    }
}
