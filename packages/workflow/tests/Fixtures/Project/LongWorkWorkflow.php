<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

/**
 * Work in three chunks that make no context call, checking for a
 * cancellation after each.
 */
#[Workflow('test.long-work')]
final readonly class LongWorkWorkflow
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf): string
    {
        $wf->step('prepare', fn (): string => $this->probe->call('prepare'));

        foreach (['chunk1', 'chunk2', 'chunk3'] as $chunk) {
            $this->probe->call($chunk);
            $wf->stopIfCancelled();
        }

        $wf->step('finish', fn (): string => $this->probe->call('finish'));

        return 'done';
    }
}
