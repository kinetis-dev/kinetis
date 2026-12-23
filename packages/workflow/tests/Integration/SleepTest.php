<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Tests\Fixtures\Project\SleepingWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Durable sleeps: a short one is woken by its delayed continuation and
 * no earlier, a long one and a run whose job was lost by
 * workflow:recover.
 */
final class SleepTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_short_sleep_resumes_no_earlier_than_due(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.sleeping' => SleepingWorkflow::class]);
        $id = (string) $harness->workflows->start(SleepingWorkflow::class, ['for' => 'PT2S']);

        $harness->work();
        $wakeAt = $harness->count('SELECT wake_at AS n FROM kinetis_workflow_steps WHERE run_id = ? AND seq = 1', $id);
        self::assertSame(['before' => 1], $harness->probe->counts);
        self::assertSame(1, $harness->jobs(), 'the delayed continuation');

        // A delivery before the wake time claims nothing.
        $harness->execute($id);
        self::assertSame(0, $harness->probe->count('after'));

        $harness->workUntilSettled($id);

        self::assertSame(WorkflowState::Completed, $harness->workflows->status($id)?->state);
        self::assertSame(1, $harness->probe->count('before'));
        self::assertGreaterThanOrEqual($wakeAt, $harness->probe->calledAt['after']);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_sleep_longer_than_a_delayed_job_is_woken_by_recover(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.sleeping' => SleepingWorkflow::class]);
        $id = (string) $harness->workflows->start(SleepingWorkflow::class, ['for' => 'P1D']);

        $harness->work();
        self::assertSame(0, $harness->jobs(), 'no delayed job carries a day');
        self::assertSame(0, $harness->engine->recover(), 'not due yet');

        $harness->offset += 86_401;
        self::assertSame(1, $harness->engine->recover());
        $harness->work();

        self::assertSame(WorkflowState::Completed, $harness->workflows->status($id)?->state);
        self::assertSame(['before' => 1, 'after' => 1], $harness->probe->counts);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_recover_pushes_a_run_whose_continuation_was_lost(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.sleeping' => SleepingWorkflow::class]);
        $id = (string) $harness->workflows->start(SleepingWorkflow::class, ['for' => 'PT0S']);
        $harness->link->execute('DELETE FROM kinetis_queue_jobs');

        self::assertSame(0, $harness->work());
        self::assertSame(1, $harness->engine->recover());
        $harness->work();

        self::assertSame(WorkflowState::Completed, $harness->workflows->status($id)?->state);
        self::assertSame(0, $harness->engine->recover(), 'a settled run is never pushed');
        self::assertNoErrors($harness);
    }
}
