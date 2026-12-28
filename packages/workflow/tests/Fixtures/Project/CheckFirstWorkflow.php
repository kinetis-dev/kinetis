<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

/**
 * Checks for a cancellation before its recorded calls, then waits for a
 * signal.
 */
#[Workflow('test.check-first')]
final readonly class CheckFirstWorkflow
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf): string
    {
        $wf->stopIfCancelled();
        $wf->step('prepare', fn (): string => $this->probe->call('prepare'));
        $wf->awaitSignal('go');

        return 'went';
    }
}
