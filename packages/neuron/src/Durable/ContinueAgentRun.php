<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use Kinetis\Container\RequestScope;
use Kinetis\Queue\Job;

/**
 * Continues one execution attempt of a run. Without a payload it resumes
 * a run whose worker died, wakes a due timer or event wait, or recovers a
 * failed run; with one it answers the run's current interruption.
 * Fenced on the run ID and attempt: a duplicate or late delivery is
 * refused by Neuron and acknowledged. A retry of a delivery whose segment
 * failed resumes the run while it is failed at a later attempt.
 */
final readonly class ContinueAgentRun implements Job
{
    /**
     * @param class-string<DurableAgent> $agentClass
     * @param array<string, mixed>|null $payload
     */
    public function __construct(
        public string $agentClass,
        public string $workflowId,
        public string $runId,
        public int $attempt,
        public ?array $payload = null,
    ) {}

    public function handle(AgentRuns $runs, RequestScope $scope): void
    {
        $runs->execute($this, $scope);
    }
}
