<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Container\AppScope;
use Kinetis\Neuron\Durable\RunIndex;
use Kinetis\Neuron\Durable\StartAgentRun;
use Kinetis\Neuron\Tests\Fixtures\Durable\ApprovalAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Neuron\Tests\Fixtures\Durable\RetainingAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\ToolAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\WaitingAgent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\Executor\WorkflowControl;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

use function Kinetis\Async\concurrently;

/**
 * neuron:prune-runs deletes settled runs with their messages and index
 * rows, and nothing else. Environment-gated; see {@see Backend}.
 */
final class PruneTest extends DurableTestCase
{
    protected static function providerPort(): int
    {
        return 18714;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_old_completed_failed_and_abandoned_runs_go_with_their_messages(string $dialect): void
    {
        $this->boot($dialect);

        $this->runs->start(ToolAgent::class, 'completed', ['question' => 'go']);
        $this->runs->start(ApprovalAgent::class, 'abandoned', ['question' => 'go']);
        $this->work();
        $this->runs->start(RetainingAgent::class, 'retained', ['question' => 'go']);
        $this->work('answer');
        $this->runs->abandon('abandoned');
        $this->fail_('failed');

        self::assertSame(WorkflowStatus::Completed, $this->runs->inspect('retained')?->status);
        self::assertSame(WorkflowStatus::Failed, $this->runs->inspect('failed')?->status);
        self::assertSame(RunIndex::ABANDONED, $this->indexRow('abandoned')['status'] ?? null);
        foreach (['completed', 'retained', 'abandoned', 'failed'] as $key) {
            self::assertNotSame([], $this->conversation($key), "{$key} has a conversation");
        }

        self::assertSame(0, $this->runs->prune(3600), 'nothing is older than the cutoff yet');

        $this->age(7200);
        self::assertSame(4, $this->runs->prune(3600));

        foreach (['completed', 'retained', 'abandoned', 'failed'] as $key) {
            self::assertNull($this->runs->inspect($key), "{$key} is gone");
            self::assertSame([], $this->conversation($key), "{$key} lost its conversation");
            self::assertNull($this->indexRow($key), "{$key} lost its index row");
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_running_and_suspended_runs_survive_whatever_their_age(string $dialect): void
    {
        $this->boot($dialect, lease: 60);
        $this->runs->start(WaitingAgent::class, 'suspended', ['mode' => 'event', 'at' => time() + 600]);
        $this->work('answer');
        $this->runs->start(ToolAgent::class, 'running', ['question' => 'go']);
        self::assertTrue($this->worker(kill: 'question', lease: 60)['killed']);
        $this->link?->execute('DELETE FROM kinetis_queue_jobs');

        // Rows that claim both runs settled long ago.
        $this->index->put($this->runs->workflowId('suspended'), 'completed', null);
        $this->index->put($this->runs->workflowId('running'), 'failed', null);
        $this->age(86400 * 30);

        self::assertSame(0, $this->runs->prune(60));

        self::assertSame(WorkflowStatus::Suspended, $this->runs->inspect('suspended')?->status);
        self::assertSame(WorkflowStatus::Running, $this->runs->inspect('running')?->status);
        self::assertSame('suspended', $this->indexRow('suspended')['status'] ?? null, 'the row was corrected from the run');
        self::assertSame('running', $this->indexRow('running')['status'] ?? null);
        self::assertNotSame([], $this->conversation('running'));
    }

    /**
     * The run changes after prune read it and before Neuron deletes it:
     * the fenced delete loses, and the run and its messages stay.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_run_that_changes_between_the_check_and_the_delete_survives(string $dialect): void
    {
        $this->boot($dialect);
        $this->fail_('moving');
        $this->age(7200);

        $workflowId = $this->runs->workflowId('moving');
        $hash = hash('sha256', $workflowId);
        $serializer = DurableHarness::serializer();
        $row = $this->link?->execute(
            "SELECT value FROM kinetis_neuron_records WHERE partition_hash = ? AND record_key = '__control'",
            [$hash],
        )->fetchRow() ?? [];
        $control = $serializer->unserialize((string) base64_decode((string) $row['value'], true));
        self::assertInstanceOf(WorkflowControl::class, $control);
        $changed = new WorkflowControl($control->runId, WorkflowStatus::Failed, $control->executionAttempt + 1);

        $holder = Backend::link($dialect);
        $deleted = null;
        concurrently([
            static function () use ($holder, $hash, $serializer, $changed): void {
                $tx = $holder->beginTransaction();
                $tx->execute("SELECT value FROM kinetis_neuron_records WHERE partition_hash = ? AND record_key = '__control' FOR UPDATE", [$hash]);
                DurableHarness::pause(0.8);
                $tx->execute(
                    "UPDATE kinetis_neuron_records SET value = ? WHERE partition_hash = ? AND record_key = '__control'",
                    [base64_encode($serializer->serialize($changed)), $hash],
                );
                $tx->commit();
            },
            function () use (&$deleted): void {
                DurableHarness::pause(0.2);
                $deleted = $this->runs->prune(3600);
            },
        ]);
        $holder->close();

        self::assertSame(0, $deleted);
        self::assertSame($control->executionAttempt + 1, $this->runs->inspect('moving')?->executionAttempt);
        self::assertNotSame([], $this->conversation('moving'));
        self::assertNotNull($this->indexRow('moving'));
    }

    /**
     * Executes a start in this process against a provider that fails,
     * leaving the run Failed.
     */
    private function fail_(string $key): void
    {
        // An earlier turn of the thread: the failed one appends nothing.
        $this->messages->append($this->runs->workflowId($key), new UserMessage('an earlier turn'));
        $app = new AppScope();
        $app->instance(DurableHarness::class, $this->harness('fail'));
        $app->boot();

        try {
            $this->runs->execute(
                new StartAgentRun(ToolAgent::class, $this->runs->workflowId($key), 'run_' . bin2hex(random_bytes(8)), ['question' => 'go']),
                $app->createRequestScope(),
            );
            self::fail('the provider failure reaches the job');
        } catch (WorkflowRefusedException $e) {
            throw $e;
        } catch (Throwable) {
        } finally {
            $app->dispose();
        }

        self::assertSame('failed', $this->indexRow($key)['status'] ?? null);
    }

    private function age(int $seconds): void
    {
        $this->link?->execute('UPDATE kinetis_neuron_run_index SET updated_at = updated_at - ?', [$seconds]);
    }
}
