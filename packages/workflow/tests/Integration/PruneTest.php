<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Tests\Fixtures\Project\SignalWorkflow;
use PHPUnit\Framework\Attributes\DataProvider;

final class PruneTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_prune_deletes_old_settled_runs_with_their_steps_and_signals_and_keeps_running_ones(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.signal' => SignalWorkflow::class]);
        $settled = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 1]);
        $harness->workflows->signal($settled, 'approve', ['ok' => true]);
        $harness->workflows->signal($settled, 'approve', ['ok' => false]);
        $waiting = (string) $harness->workflows->start(SignalWorkflow::class, ['waits' => 1]);
        $harness->work();

        self::assertSame(0, $harness->engine->prune(3600), 'nothing settled an hour ago');

        $harness->offset += 3601;
        self::assertSame(1, $harness->engine->prune(3600));

        self::assertNull($harness->workflows->status($settled));
        self::assertNotNull($harness->workflows->status($waiting));
        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ?', $settled));
        self::assertSame(0, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_signals WHERE run_id = ?', $settled));
        self::assertSame(1, $harness->count('SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ?', $waiting));
        self::assertNoErrors($harness);
    }
}
