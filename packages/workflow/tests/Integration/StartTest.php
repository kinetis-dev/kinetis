<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use DateTimeImmutable;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;
use Kinetis\Workflow\ExecuteWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Priority;
use Kinetis\Workflow\Tests\Fixtures\Project\KeyedWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Project\SignalWorkflow;
use Kinetis\Workflow\Tests\Fixtures\RecordingQueue;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RuntimeException;

final class StartTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_start_with_an_existing_id_returns_it_without_a_second_run(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);

        $first = $harness->workflows->start(SignalWorkflow::class, ['waits' => 1], id: 'order-7');
        $second = $harness->workflows->start(SignalWorkflow::class, ['waits' => 5], id: 'order-7');

        self::assertSame('order-7', $first->value);
        self::assertSame('order-7', $second->value);
        self::assertSame(1, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_runs'));
        self::assertSame(1, $harness->jobs());
        self::assertSame(1, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_runs WHERE args = '{\"waits\":1}'"));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_start_on_a_transaction_commits_or_rolls_back_with_it(string $dialect): void
    {
        $link = $this->database($dialect);
        $harness = $this->harness($link, ['test.signal' => SignalWorkflow::class]);
        $guard = new TransactionGuard(new NullLogger());

        try {
            $guard->transaction($link, static function (SqlTransaction $tx) use ($harness): void {
                $harness->workflows->start(SignalWorkflow::class, ['waits' => 1], id: 'rolled-back', on: $tx);

                throw new RuntimeException('the caller fails');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_runs'));
        self::assertSame(0, $harness->jobs());

        $guard->transaction($link, static function (SqlTransaction $tx) use ($harness): void {
            $harness->workflows->start(SignalWorkflow::class, ['waits' => 1], id: 'committed', on: $tx);
        });

        // The SQL queue shares the database: the job was written on the transaction.
        self::assertSame(1, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_runs WHERE id = 'committed'"));
        self::assertSame(1, $harness->jobs());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_another_queue_is_pushed_to_only_once_the_transaction_commits(string $dialect): void
    {
        $link = $this->database($dialect);
        $queue = new RecordingQueue();
        $harness = $this->harness($link, ['test.signal' => SignalWorkflow::class], queue: $queue);
        $guard = new TransactionGuard(new NullLogger());

        try {
            $guard->transaction($link, static function (SqlTransaction $tx) use ($harness): void {
                $harness->workflows->start(SignalWorkflow::class, ['waits' => 1], on: $tx);

                throw new RuntimeException('the caller fails');
            });
        } catch (RuntimeException) {
        }

        self::assertSame([], $queue->pushed);

        $guard->transaction($link, static function (SqlTransaction $tx) use ($harness, $queue): void {
            $harness->workflows->start(SignalWorkflow::class, ['waits' => 1], id: 'later', on: $tx);
            self::assertSame([], $queue->pushed, 'nothing before the commit');
        });

        self::assertCount(1, $queue->pushed);
        self::assertEquals(new ExecuteWorkflow('later'), $queue->pushed[0]['job']);
        self::assertSame(Harness::QUEUE, $queue->pushed[0]['queue']);
        self::assertSame(0, $harness->jobs());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_arguments_follow_the_job_argument_rule_and_step_keys_and_now_are_stable(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.keyed' => KeyedWorkflow::class]);
        $placedAt = new DateTimeImmutable('2026-12-23T10:00:00+00:00');
        $id = (string) $harness->workflows->start(KeyedWorkflow::class, ['priority' => Priority::High, 'placedAt' => $placedAt], id: 'keyed');

        self::assertSame(1, $harness->count(
            "SELECT COUNT(*) AS n FROM kinetis_workflow_runs WHERE args = '{\"priority\":\"high\",\"placedAt\":\"2026-12-23T10:00:00.000000+00:00\"}'",
        ));

        $harness->work();
        $status = $harness->workflows->status($id);

        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertIsArray($status->result);
        self::assertSame(['keyed:0', 'high', '2026-12-23T10:00:00+00:00'], \array_slice($status->result, 0, 3));
        self::assertSame(
            1,
            $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ? AND seq = 1 AND kind = ? AND result = ?', $id, 'now', json_encode($status->result[3])),
        );
    }
}
