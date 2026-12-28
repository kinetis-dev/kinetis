<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Tests\Fixtures\Project\CheckFirstWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Project\LongWorkWorkflow;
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

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_stop_if_cancelled_stops_work_between_context_calls(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.long-work' => LongWorkWorkflow::class]);
        $id = (string) $harness->workflows->start(LongWorkWorkflow::class, []);
        // Requested while the run works, as tasks/cancel arrives from
        // another process.
        $harness->probe->hooks['chunk2'] = static function () use ($harness, $id): void {
            $harness->workflows->cancel($id);
        };
        $harness->work();

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(WorkflowCancelled::class, $status->failureClass);
        self::assertSame(['prepare' => 1, 'chunk1' => 1, 'chunk2' => 1], $harness->probe->counts);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_stop_if_cancelled_settles_a_run_as_cancelled_before_it_replays_its_records(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.check-first' => CheckFirstWorkflow::class]);
        $id = (string) $harness->workflows->start(CheckFirstWorkflow::class, []);
        $harness->work();
        self::assertSame(0, $harness->jobs(), 'parked at the signal');

        self::assertTrue($harness->workflows->cancel($id));
        $harness->work();

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(WorkflowCancelled::class, $status->failureClass, 'cancelled, not short of its records');
        self::assertSame(1, $harness->probe->count('prepare'));
        self::assertNoErrors($harness);
    }
}
