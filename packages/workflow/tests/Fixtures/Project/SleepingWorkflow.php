<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use DateInterval;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.sleeping')]
final readonly class SleepingWorkflow
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf, string $for): string
    {
        $wf->step('before', fn (): string => $this->probe->call('before'));
        $wf->sleep(new DateInterval($for));

        return $wf->step('after', fn (): string => $this->probe->call('after'));
    }
}
