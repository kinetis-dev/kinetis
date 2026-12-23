<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use DateInterval;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.signal')]
final readonly class SignalWorkflow
{
    /**
     * @return list<?array<array-key, mixed>>
     */
    public function run(WorkflowContext $wf, int $waits, ?string $timeout = null): array
    {
        $payloads = [];

        for ($i = 0; $i < $waits; $i++) {
            $payloads[] = $wf->awaitSignal('approve', $timeout === null ? null : new DateInterval($timeout));
        }

        return $payloads;
    }
}
