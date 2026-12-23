<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Versions;

use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

/**
 * OrderV1 with its two recorded steps swapped.
 * The test registers it as "test.order"; discovery never sees it.
 */
final readonly class OrderV2
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf): string
    {
        $wf->step('ship', fn (): string => $this->probe->call('ship'));
        $wf->step('charge', fn (): string => $this->probe->call('charge'));
        $wf->awaitSignal('go');

        return 'v2';
    }
}
