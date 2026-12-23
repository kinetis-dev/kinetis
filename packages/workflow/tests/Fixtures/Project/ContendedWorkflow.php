<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.contended')]
final readonly class ContendedWorkflow
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf): string
    {
        $worker = $wf->step('slow', fn (): string => $this->probe->call('slow'));
        $wf->step('after', fn (): string => $this->probe->call('after'));

        return $worker;
    }
}
