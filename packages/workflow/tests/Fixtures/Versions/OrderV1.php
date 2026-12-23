<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Versions;

use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

/**
 * The recorded version: charge, ship, then a wait.
 * The test registers it as "test.order"; discovery never sees it.
 */
final readonly class OrderV1
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf): string
    {
        $wf->step('charge', fn (): string => $this->probe->call('charge'));
        $wf->step('ship', fn (): string => $this->probe->call('ship'));
        $wf->awaitSignal('go');

        return 'v1';
    }
}
