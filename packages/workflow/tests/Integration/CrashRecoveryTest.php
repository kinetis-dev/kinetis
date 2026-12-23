<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Tests\Fixtures\Effects;
use Kinetis\Workflow\Tests\Fixtures\Project\CrashingWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A worker process that ends between a step's execution and its
 * checkpoint: a step() runs again, a transaction() step's writes commit
 * once, with its record.
 */
final class CrashRecoveryTest extends IntegrationTestCase
{
    private const int LEASE = 1;

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_step_runs_again_after_a_crash_and_a_committed_transaction_step_does_not(string $dialect): void
    {
        $link = $this->database($dialect);
        $harness = $this->harness($link, ['test.crashing' => CrashingWorkflow::class], self::LEASE, effects: new Effects($this->link($dialect)));
        $id = (string) $harness->workflows->start(CrashingWorkflow::class, ['order' => 'o-1']);

        // Dies inside the transaction step: its write and its record roll back together.
        self::assertSame(1, $this->worker($dialect, 'book'));
        self::assertSame(['book-attempt' => 1], $this->effects($harness));
        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps'));

        // Past the lease and the queue's visibility timeout, a worker that
        // dies once the transaction step has committed: its write and its
        // record are both there.
        sleep(3);
        self::assertSame(1, $this->worker($dialect, 'book-committed'));
        self::assertSame(['book' => 1, 'book-attempt' => 2], $this->effects($harness));
        self::assertSame(1, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps'));

        // A worker that replays the committed step without running it, and
        // dies inside the plain step, after its effect.
        sleep(3);
        self::assertSame(1, $this->worker($dialect, 'charge'));
        self::assertSame(['book' => 1, 'book-attempt' => 2, 'charge' => 1], $this->effects($harness));

        sleep(3);
        $harness->workUntilSettled($id);

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame('booked o-1', $status->result);
        // The committed transaction step is replayed, not run; the step runs again.
        self::assertSame(['book' => 1, 'book-attempt' => 2, 'charge' => 2], $this->effects($harness));
        self::assertNoErrors($harness);
    }

    /**
     * @return array<string, int>
     */
    private function effects(Harness $harness): array
    {
        $counts = [];

        foreach ($harness->link->query('SELECT name, COUNT(*) AS n FROM workflow_test_effects GROUP BY name ORDER BY name') as $row) {
            $counts[(string) $row['name']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Runs one delivery in a worker process that ends at $crashAt, and
     * returns its exit code.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    private function worker(string $dialect, string $crashAt): int
    {
        $process = proc_open(
            [PHP_BINARY, \dirname(__DIR__) . '/Fixtures/crash-worker.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            ['WORKFLOW_DIALECT' => $dialect, 'WORKFLOW_CRASH_AT' => $crashAt, 'WORKFLOW_LEASE' => (string) self::LEASE] + getenv(),
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('The worker did not start.');
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame('', trim((string) $output), 'the worker wrote nothing');

        return $exit;
    }
}
