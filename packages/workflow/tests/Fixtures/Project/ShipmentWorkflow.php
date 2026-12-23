<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use DateInterval;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.shipment')]
final readonly class ShipmentWorkflow
{
    public function __construct(private Probe $probe) {}

    public function run(WorkflowContext $wf, bool $rethrow): string
    {
        $wf->step('charge', fn (): string => $this->probe->call('charge'));

        try {
            $wf->awaitSignal('delivered', new DateInterval('P14D'));
        } catch (WorkflowCancelled $cancelled) {
            $wf->step('refund', fn (): string => $this->probe->call('refund'));

            if ($rethrow) {
                throw $cancelled;
            }

            return 'refunded';
        }

        return 'delivered';
    }
}
