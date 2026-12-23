<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Exception\WorkflowNotRunning;
use Kinetis\Workflow\Tests\Fixtures\Project\SignalWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignalTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_signals_sent_before_the_wait_are_buffered_and_each_consumed_once_in_order(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);
        $id = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 2]);
        $harness->workflows->signal($id, 'approve', ['by' => 'ann']);
        $harness->workflows->signal($id, 'approve', ['by' => 'bo']);
        $harness->workflows->signal($id, 'approve', ['by' => 'cy']);

        $harness->work();

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame([['by' => 'ann'], ['by' => 'bo']], $status->result);
        self::assertSame(2, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_signals WHERE consumed_seq IS NOT NULL'));
        self::assertSame(1, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_signals WHERE consumed_seq IS NULL AND payload = '{\"by\":\"cy\"}'"));
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_signal_wakes_a_waiting_run(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);
        $id = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 1]);
        $harness->work();
        self::assertSame(0, $harness->jobs(), 'a wait without a timeout pushes nothing');

        $harness->workflows->signal($id, 'approve', ['ok' => true]);
        $harness->work();

        self::assertSame([['ok' => true]], $harness->workflows->status($id)?->result);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_wait_returns_null_once_its_timeout_passes(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);
        $id = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 1, 'timeout' => 'PT1S']);

        $harness->workUntilSettled($id);

        self::assertSame([null], $harness->workflows->status($id)?->result);
        self::assertNoErrors($harness);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_signalling_a_settled_or_unknown_run_is_refused(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);
        $id = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 0]);
        $harness->work();
        self::assertSame(WorkflowState::Completed, $harness->workflows->status($id)?->state);

        try {
            $harness->workflows->signal($id, 'approve');
            self::fail('A settled run took a signal.');
        } catch (WorkflowNotRunning $refused) {
            self::assertSame($id, $refused->runId);
        }

        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_signals'));
        self::assertSame(0, $harness->jobs());

        $this->expectException(WorkflowNotRunning::class);
        $harness->workflows->signal('no-such-run', 'approve');
    }
}
