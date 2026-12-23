<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Versions;

use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

/**
 * OrderV1 with a required parameter its recorded runs' arguments lack.
 * The test registers it as "test.order"; discovery never sees it.
 */
final readonly class OrderV5
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf, string $customer): string
    {
        $wf->step('charge', fn (): string => $this->probe->call('charge'));
        $wf->step('ship', fn (): string => $this->probe->call('ship'));
        $wf->awaitSignal('go');

        return $customer;
    }
}
