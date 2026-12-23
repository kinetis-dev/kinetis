<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Durable\AgentRuns;
use Kinetis\Neuron\Durable\ContinueAgentRun;
use Kinetis\Neuron\Durable\RunIndex;
use Kinetis\Neuron\Tests\Fixtures\Durable\ApprovalAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\ToolAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\WaitingAgent;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Workflow\Interrupt\SleepUntilRequest;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Starting, answering, waking, recovering and abandoning durable runs.
 * Environment-gated; see {@see Backend}.
 */
final class AgentRunsTest extends DurableTestCase
{
    protected static function providerPort(): int
    {
        return 18713;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_redelivered_start_under_a_fresh_lease_is_acknowledged_and_the_sweeper_resumes_the_run_later(string $dialect): void
    {
        $this->boot($dialect, lease: 7);
        $runId = $this->runs->start(ToolAgent::class, 'fresh', ['question' => 'go']);
        self::assertTrue($this->worker(kill: 'question', lease: 7)['killed']);

        usleep((self::VISIBILITY + 1) * 1_000_000);
        self::assertCleanExit($this->worker(lease: 7));

        $run = $this->runs->inspect('fresh');
        self::assertSame(WorkflowStatus::Running, $run?->status);
        self::assertSame($runId, $run->runId);
        self::assertCount(1, self::$provider->requests(), 'the redelivered start did not run the turn again');
        self::assertSame(0, $this->queued(), 'the redelivery was acknowledged');
        self::assertSame($run->leaseExpiresAt, (int) $this->indexRow('fresh')['due_at']);
        self::assertSame(0, $this->runs->recover(), 'nothing is due while the lease holds');

        $this->waitUntil((int) $run->leaseExpiresAt);
        self::assertSame(1, $this->runs->recover());
        self::assertSame(1, $this->work());

        self::assertNull($this->runs->inspect('fresh'));
        self::assertSame(1, $this->harness()->effects());
        self::assertCount(2, self::$provider->requests());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_sleeping_run_is_woken_by_the_sweeper_after_its_time_and_not_before(string $dialect): void
    {
        $this->boot($dialect);
        $at = time() + 3;
        $this->runs->start(WaitingAgent::class, 'sleep', ['mode' => 'sleep', 'at' => $at]);
        self::assertSame(1, $this->work('answer'));

        $run = $this->runs->inspect('sleep');
        self::assertSame(WorkflowStatus::Suspended, $run?->status);
        self::assertInstanceOf(SleepUntilRequest::class, $run->interrupt);
        self::assertSame(['status' => 'suspended', 'due_at' => $at], $this->dueRow('sleep'));
        self::assertSame(0, $this->runs->recover());
        self::assertSame(0, $this->queued());

        $this->waitUntil($at);
        self::assertSame(1, $this->runs->recover());
        self::assertSame(1, $this->work('answer'));

        self::assertNull($this->runs->inspect('sleep'));
        self::assertSame('UserMessage: woke', $this->conversation('sleep')[0]);
        self::assertCount(1, self::$provider->requests(), 'the provider was asked only after the wake');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_an_event_wait_expires_through_the_sweeper_after_its_deadline_and_not_before(string $dialect): void
    {
        $this->boot($dialect);
        $at = time() + 3;
        $this->runs->start(WaitingAgent::class, 'wait', ['mode' => 'event', 'at' => $at]);
        self::assertSame(1, $this->work('answer'));
        self::assertSame(['status' => 'suspended', 'due_at' => $at], $this->dueRow('wait'));
        self::assertSame(0, $this->runs->recover());

        $this->waitUntil($at);
        self::assertSame(1, $this->runs->recover());
        self::assertSame(1, $this->work('answer'));

        self::assertNull($this->runs->inspect('wait'));
        self::assertSame('UserMessage: expired', $this->conversation('wait')[0]);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_signal_after_the_wait_deadline_is_refused_and_pushes_no_job(string $dialect): void
    {
        $this->boot($dialect);
        $at = time() + 2;
        $this->runs->start(WaitingAgent::class, 'wait', ['mode' => 'event', 'at' => $at]);
        self::assertSame(1, $this->work('answer'));
        $this->waitUntil($at);

        try {
            $this->runs->signal('wait', 'approved', ['by' => 'ops']);
            self::fail('a signal after the deadline is refused');
        } catch (InputTranslationException $refused) {
            self::assertStringContainsString('has expired', $refused->getMessage());
        }

        self::assertSame(0, $this->queued(), 'the refused signal pushed no job');
        self::assertSame(WorkflowStatus::Suspended, $this->runs->inspect('wait')?->status);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_an_event_delivered_from_a_request_answers_the_wait_in_the_worker(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(WaitingAgent::class, 'wait', ['mode' => 'event', 'at' => time() + 600]);
        self::assertSame(1, $this->work('answer'));

        try {
            $this->runs->signal('wait', 'other');
            self::fail('a signal the run does not wait for is refused');
        } catch (InputTranslationException) {
        }

        $this->runs->signal('wait', 'approved', ['by' => 'ops']);
        self::assertSame([], self::$provider->requests(), 'the request ran no node');
        self::assertSame(1, $this->work('answer'));

        self::assertNull($this->runs->inspect('wait'));
        self::assertSame('UserMessage: event {"by":"ops"}', $this->conversation('wait')[0]);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_an_approval_submitted_from_a_request_runs_in_the_worker(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ApprovalAgent::class, 'approve', ['question' => 'charge it']);
        self::assertSame(1, $this->work());

        $run = $this->runs->inspect('approve');
        self::assertSame(WorkflowStatus::Suspended, $run?->status);
        self::assertInstanceOf(ApprovalRequest::class, $run->interrupt);
        self::assertSame(0, $this->harness()->effects());
        self::assertCount(1, self::$provider->requests());

        $ids = array_map(static fn (Action $action): string => $action->id, $run->interrupt->getActions());
        $this->runs->submitApprovalDecisions('approve', array_fill_keys($ids, 'approve'));

        self::assertCount(1, self::$provider->requests(), 'the request called no provider');
        self::assertSame(0, $this->harness()->effects(), 'the request ran no tool');
        self::assertSame(1, $this->queued());

        self::assertSame(1, $this->work());
        self::assertNull($this->runs->inspect('approve'));
        self::assertSame(1, $this->harness()->effects());
        self::assertCount(2, self::$provider->requests());

        $this->expectException(InputTranslationException::class);
        $this->runs->submitApprovalDecisions('approve', array_fill_keys($ids, 'approve'));
    }

    /**
     * The approved tool runs, then the provider fails: the run is Failed at
     * the attempt the continuation claimed, and the queue's retry of the
     * same job, fenced on the attempt before, resumes it.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_continuation_whose_segment_failed_is_resumed_by_its_retry(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ApprovalAgent::class, 'retry', ['question' => 'charge it']);
        self::assertSame(1, $this->work());

        $run = $this->runs->inspect('retry');
        $ids = array_map(static fn (Action $action): string => $action->id, $run?->interrupt?->getActions() ?? []);
        $this->runs->submitApprovalDecisions('retry', array_fill_keys($ids, 'approve'));

        self::assertSame(1, $this->work('fail', max: 1, failing: true));
        $failed = $this->runs->inspect('retry');
        self::assertSame(WorkflowStatus::Failed, $failed?->status);
        self::assertSame((int) $run?->executionAttempt + 1, $failed->executionAttempt);
        self::assertSame(1, $this->harness()->effects());
        self::assertSame(1, $this->queued(), 'the failed delivery was released for a retry');

        usleep(1_500_000);
        self::assertSame(1, $this->work());

        self::assertNull($this->runs->inspect('retry'), 'the retry completed the run');
        self::assertSame(1, $this->harness()->effects(), 'the approved tool ran once');
        self::assertSame(0, $this->queued());
        $conversation = $this->conversation('retry');
        self::assertStringStartsWith('AssistantMessage: answer after', (string) end($conversation));
    }

    /**
     * Each retry carries the job's original attempt while each resume
     * claims a new one: after two failed deliveries the run is two
     * attempts past the job, and the third delivery still resumes it.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_continuation_that_fails_twice_is_resumed_by_its_third_delivery(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ApprovalAgent::class, 'twice', ['question' => 'charge it']);
        self::assertSame(1, $this->work());

        $run = $this->runs->inspect('twice');
        $ids = array_map(static fn (Action $action): string => $action->id, $run?->interrupt?->getActions() ?? []);
        $this->runs->submitApprovalDecisions('twice', array_fill_keys($ids, 'approve'));

        self::assertSame(1, $this->work('fail', max: 1, failing: true));
        usleep(1_500_000);
        self::assertSame(1, $this->work('fail', max: 1, failing: true));

        $failed = $this->runs->inspect('twice');
        self::assertSame(WorkflowStatus::Failed, $failed?->status);
        self::assertSame((int) $run?->executionAttempt + 2, $failed->executionAttempt);
        self::assertSame(1, $this->queued(), 'the second failed delivery was released for a retry');

        usleep(2_500_000);
        self::assertSame(1, $this->work());

        self::assertNull($this->runs->inspect('twice'), 'the third delivery completed the run');
        self::assertSame(1, $this->harness()->effects(), 'the approved tool ran once');
        self::assertSame(0, $this->queued());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_key_holds_one_run_until_it_is_abandoned(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ApprovalAgent::class, 'one', ['question' => 'charge it']);
        self::assertSame(1, $this->work());

        try {
            $this->runs->start(ApprovalAgent::class, 'one', ['question' => 'again']);
            self::fail('a second run on a held key is refused');
        } catch (RunInFlightException $e) {
            self::assertSame(WorkflowStatus::Suspended, $e->status);
        }
        self::assertSame(0, $this->queued());

        self::assertTrue($this->runs->abandon('one'));
        self::assertNull($this->runs->inspect('one'));
        self::assertSame(RunIndex::ABANDONED, $this->indexRow('one')['status'] ?? null);
        self::assertFalse($this->runs->abandon('one'));

        $this->runs->start(ApprovalAgent::class, 'one', ['question' => 'again']);
        self::assertSame(1, $this->queued());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_late_duplicate_continuation_is_acknowledged_without_running(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ApprovalAgent::class, 'late', ['question' => 'charge it']);
        $this->work();
        $run = $this->runs->inspect('late');
        $ids = array_map(static fn (Action $action): string => $action->id, $run?->interrupt?->getActions() ?? []);
        $this->runs->submitApprovalDecisions('late', array_fill_keys($ids, 'approve'));
        $this->work();

        $this->queue->push(new ContinueAgentRun(ApprovalAgent::class, $this->runs->workflowId('late'), (string) $run?->runId, (int) $run?->executionAttempt, array_fill_keys($ids, 'approve')));
        self::assertSame(1, $this->work());

        self::assertSame(0, $this->queued());
        self::assertSame(1, $this->harness()->effects());
        self::assertCount(2, self::$provider->requests());
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_crashed_run_whose_index_row_is_lost_or_stale_is_recovered_by_the_repair_scan(string $dialect): void
    {
        foreach (['lost', 'stale'] as $damage) {
            $this->boot($dialect);
            $this->runs->start(ToolAgent::class, $damage, ['question' => 'go']);
            self::assertTrue($this->worker(kill: 'tool-result')['killed']);
            $this->link?->execute('DELETE FROM kinetis_queue_jobs');

            if ($damage === 'lost') {
                $this->index->forget($this->runs->workflowId($damage));
            } else {
                $this->index->put($this->runs->workflowId($damage), 'running', time() + 3600);
            }

            $this->waitUntil((int) $this->runs->inspect($damage)?->leaseExpiresAt);
            self::assertSame(0, $this->runs->recover(), "{$damage}: the index hides the run");
            self::assertSame(1, $this->runs->repair());
            self::assertSame(1, $this->runs->recover(), "{$damage}: the repaired row is due");
            self::assertSame(1, $this->work());

            self::assertNull($this->runs->inspect($damage));
            self::assertSame(1, $this->harness()->effects());
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_row_is_only_a_hint(string $dialect): void
    {
        $this->boot($dialect, lease: 60);
        $this->runs->start(ToolAgent::class, 'held', ['question' => 'go']);
        self::assertTrue($this->worker(kill: 'question', lease: 60)['killed']);
        $this->link?->execute('DELETE FROM kinetis_queue_jobs');
        $lease = (int) $this->runs->inspect('held')?->leaseExpiresAt;

        $this->index->put($this->runs->workflowId('held'), 'running', time() - 10);
        $this->index->put($this->runs->workflowId('ghost'), 'running', time() - 10);

        self::assertSame(0, $this->runs->recover(), 'a run under a fresh lease and a run that never ignited dispatch nothing');
        self::assertSame(0, $this->queued());
        self::assertSame(['status' => 'running', 'due_at' => $lease], $this->dueRow('held'));
        self::assertNull($this->indexRow('ghost'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_one_sweep_dispatches_at_most_one_batch(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ToolAgent::class, 'origin', ['question' => 'go']);
        self::assertTrue($this->worker(kill: 'question')['killed']);
        $this->link?->execute('DELETE FROM kinetis_queue_jobs');
        $this->waitUntil((int) $this->runs->inspect('origin')?->leaseExpiresAt);

        $records = iterator_to_array($this->link?->execute(
            "SELECT record_key, value FROM kinetis_neuron_records WHERE partition_name = 'agent:origin'",
        ) ?? []);
        for ($i = 0; $i < AgentRuns::BATCH + 5; $i++) {
            $workflowId = $this->runs->workflowId("copy-{$i}");
            foreach ($records as $record) {
                $this->link?->execute(
                    'INSERT INTO kinetis_neuron_records (partition_hash, record_key, partition_name, value) VALUES (?, ?, ?, ?)',
                    [hash('sha256', $workflowId), $record['record_key'], $workflowId, $record['value']],
                );
            }
            $this->index->put($workflowId, 'running', time() - 1);
        }

        self::assertSame(AgentRuns::BATCH, $this->runs->recover());
        self::assertSame(AgentRuns::BATCH, $this->queued());
    }

    /**
     * @return array{status: string, due_at: int|null}|null
     */
    private function dueRow(string $key): ?array
    {
        $row = $this->indexRow($key);

        return $row === null ? null : [
            'status' => (string) $row['status'],
            'due_at' => $row['due_at'] === null ? null : (int) $row['due_at'],
        ];
    }

    private function waitUntil(int $timestamp): void
    {
        while (time() <= $timestamp) {
            usleep(200_000);
        }
    }
}
