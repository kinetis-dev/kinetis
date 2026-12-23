<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use DateTimeImmutable;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Priority;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.keyed')]
final readonly class KeyedWorkflow
{
    /**
     * @return array{string, string, string, string}
     */
    public function run(WorkflowContext $wf, Priority $priority, DateTimeImmutable $placedAt): array
    {
        $key = $wf->step('key', fn (): string => $wf->stepKey());
        $now = $wf->now();

        return [$key, $priority->value, $placedAt->format(DATE_ATOM), $now->format('Y-m-d\TH:i:s.uP')];
    }
}
