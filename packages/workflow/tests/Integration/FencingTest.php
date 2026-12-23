<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Tests\Fixtures\Project\ContendedWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two workers on one run: a delivery while the run is leased is
 * acknowledged without running anything, and the worker whose lease
 * expired has its checkpoint refused.
 */
final class FencingTest extends IntegrationTestCase
{
    private const int LEASE = 30;

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_duplicate_delivery_is_refused_and_a_stale_worker_s_checkpoint_is_refused(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.contended' => ContendedWorkflow::class], self::LEASE);
        $id = (string) $harness->workflows->start(ContendedWorkflow::class);
        $probe = $harness->probe;

        // Worker A runs "slow". While A holds the lease a second delivery
        // claims nothing; once A's lease has expired, worker B claims the
        // run and finishes it before A's step returns.
        // Assertions stay outside the hook: inside a step closure a failed
        // one would count as the step's own failure.
        $duringLease = null;
        $probe->label = 'A';
        $probe->hooks['slow'] = function () use ($harness, $probe, $id, &$duringLease): void {
            $harness->execute($id);
            $duringLease = $probe->counts;

            $harness->offset += self::LEASE + 1;
            $probe->label = 'B';
            $harness->execute($id);
        };
        $harness->execute($id);

        self::assertSame(['slow' => 1], $duringLease, 'a delivery during the lease runs nothing');

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame('B', $status->result);
        self::assertSame(2, $probe->count('slow'));
        // A never got past its refused checkpoint.
        self::assertSame(1, $probe->count('after'));
        self::assertSame(2, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ?', $id));
        self::assertSame(1, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ? AND seq = 0 AND result = '\"B\"'", $id));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_queued_duplicate_of_a_finished_run_is_acknowledged_without_running(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.contended' => ContendedWorkflow::class]);
        $id = (string) $harness->workflows->start(ContendedWorkflow::class);
        $harness->store->push($id);

        self::assertSame(2, $harness->work());
        self::assertSame(1, $harness->probe->count('slow'));
        self::assertSame(0, $harness->jobs());
        self::assertSame(WorkflowState::Completed, $harness->workflows->status($id)?->state);
        self::assertNoErrors($harness);
    }
}
