<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Tests\Fixtures\Project\ShipmentWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;

final class CancelTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_cancel_wakes_a_run_in_a_long_wait_and_its_compensation_runs_once(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.shipment' => ShipmentWorkflow::class]);
        $id = (string) $harness->workflows->start(ShipmentWorkflow::class, ['rethrow' => true]);
        $harness->work();
        self::assertSame(0, $harness->jobs(), 'parked for fourteen days with no job');

        self::assertTrue($harness->workflows->cancel($id));
        $harness->work();

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(WorkflowCancelled::class, $status->failureClass);
        self::assertSame(['charge' => 1, 'refund' => 1], $harness->probe->counts);

        self::assertFalse($harness->workflows->cancel($id), 'a settled run is not cancelled');
        self::assertSame(0, $harness->engine->recover());
        $harness->work();
        self::assertSame(1, $harness->probe->count('refund'));
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_run_that_catches_the_cancellation_and_returns_completes(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.shipment' => ShipmentWorkflow::class]);
        $id = (string) $harness->workflows->start(ShipmentWorkflow::class, ['rethrow' => false]);
        $harness->work();
        $harness->workflows->cancel($id);
        $harness->workflows->cancel($id);
        $harness->work();

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame('refunded', $status->result);
        self::assertSame(1, $harness->probe->count('refund'));
        self::assertNoErrors($harness);
    }
}
