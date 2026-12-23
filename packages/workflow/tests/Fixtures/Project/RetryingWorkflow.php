<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.retrying')]
final readonly class RetryingWorkflow
{
    public function __construct(private Probe $probe) {}

    /**
     * @return array{string, string, string}
     */
    public function run(WorkflowContext $wf, int $attempts): array
    {
        $wf->step('charge', fn (): string => $this->probe->call('charge'));

        try {
            $wf->step('ship', fn (): never => $this->probe->fail('ship'), maxAttempts: $attempts);
        } catch (StepFailed $failed) {
            $wf->step('refund', fn (): string => $this->probe->call('refund'));

            return [$failed->step, $failed->failureClass, $failed->failureMessage];
        }

        return ['shipped', '', ''];
    }
}
