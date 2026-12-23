<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Tests\Fixtures\Project\RefusedTransactionWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Project\RetryingWorkflow;
use Kinetis\Workflow\WorkflowState;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class RetryTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_step_out_of_attempts_surfaces_as_step_failed_and_compensation_runs_once(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.retrying' => RetryingWorkflow::class], retryBaseDelaySeconds: 1);
        $started = microtime(true);
        $id = (string) $harness->workflows->start(RetryingWorkflow::class, ['attempts' => 3]);

        $harness->workUntilSettled($id);

        // The queue worker's schedule over a base of one second: one
        // second before the second attempt, two before the third.
        self::assertGreaterThanOrEqual(2.0, microtime(true) - $started);

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame(['ship', RuntimeException::class, 'ship is down'], $status->result);
        self::assertSame(['charge' => 1, 'ship' => 3, 'refund' => 1], $harness->probe->counts);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_throwing_transaction_step_rolls_back_and_fails_without_a_retry(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.refused-transaction' => RefusedTransactionWorkflow::class]);
        $id = (string) $harness->workflows->start(RefusedTransactionWorkflow::class);

        $harness->work();

        self::assertSame(LogicException::class . ': out of stock', $harness->workflows->status($id)?->result);
        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM workflow_test_effects'));
        self::assertSame(1, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ? AND outcome = 'failed' AND attempts = 1", $id));
        self::assertNoErrors($harness);
    }
}
