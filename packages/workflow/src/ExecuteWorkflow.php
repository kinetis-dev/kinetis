<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use Kinetis\Container\RequestScope;
use Kinetis\Queue\Job;

/**
 * Continues one run. It carries no attempt: each delivery tries to claim
 * the run, and a delivery whose claim is refused (the run is not due, is
 * leased to another worker, or has settled) is acknowledged without
 * running anything, so duplicates are harmless.
 */
final readonly class ExecuteWorkflow implements Job
{
    public function __construct(
        public string $runId,
    ) {}

    public function handle(WorkflowEngine $engine, RequestScope $scope): void
    {
        $engine->execute($this->runId, $scope);
    }
}
