<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\DuplicateProject;

use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.twice')]
final readonly class First
{
    public function run(WorkflowContext $wf): void {}
}
