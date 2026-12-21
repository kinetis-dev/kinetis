<?php

declare(strict_types=1);

namespace Kinetis\Tests\Instrumentation;

use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The per-query and task hooks skip their backend call only while no
 * backend is installed; any installed backend sees every call, in
 * order, with its arguments, from the hook after the swap on.
 */
final class TelemetryQueryHooksTest extends TestCase
{
    public function test_an_installed_backend_receives_every_query_hook_in_order(): void
    {
        $telemetry = new Telemetry();
        self::assertNull($telemetry->queryDispatched('mysql', 'SELECT 0'));
        $telemetry->queryServerStarted(null);
        $telemetry->queryReaped(null, null);

        $recording = new RecordingTelemetry();
        $failure = new RuntimeException('query failed');
        $telemetry->swap($recording);

        $first = $telemetry->queryDispatched('mysql', 'SELECT 1');
        $telemetry->queryServerStarted($first);
        $telemetry->queryReaped($first, null);
        $second = $telemetry->queryDispatched('postgresql', 'SELECT 2');
        $telemetry->queryServerStarted($second);
        $telemetry->queryReaped($second, $failure);

        $telemetry->swap(new NullTelemetry());
        self::assertNull($telemetry->queryDispatched('mysql', 'SELECT 3'));
        $telemetry->queryReaped(3, null);

        self::assertSame([
            ['queryDispatched', ['mysql', 'SELECT 1']],
            ['queryServerStarted', [1]],
            ['queryReaped', [1, null]],
            ['queryDispatched', ['postgresql', 'SELECT 2']],
            ['queryServerStarted', [2]],
            ['queryReaped', [2, $failure]],
        ], $recording->calls);
    }

    public function test_an_installed_backend_receives_every_task_hook_in_order(): void
    {
        $telemetry = new Telemetry();
        self::assertNull($telemetry->taskBatchStarted(1));
        self::assertNull($telemetry->taskStarted(0, null));
        $telemetry->taskEnded(null, null);
        $telemetry->taskBatchEnded(null);

        $recording = new RecordingTelemetry();
        $failure = new RuntimeException('task failed');
        $telemetry->swap($recording);

        $batch = $telemetry->taskBatchStarted(2);
        $first = $telemetry->taskStarted(0, $batch);
        $telemetry->taskEnded($first, null);
        $second = $telemetry->taskStarted(1, $batch);
        $telemetry->taskEnded($second, $failure);
        $telemetry->taskBatchEnded($batch);

        $telemetry->swap(new NullTelemetry());
        self::assertNull($telemetry->taskBatchStarted(3));
        $telemetry->taskBatchEnded(4);

        self::assertSame([
            ['taskBatchStarted', [2]],
            ['taskStarted', [0, 1]],
            ['taskEnded', [2, null]],
            ['taskStarted', [1, 1]],
            ['taskEnded', [3, $failure]],
            ['taskBatchEnded', [1]],
        ], $recording->calls);
    }

    public function test_a_failing_backend_stays_contained_on_the_query_hooks(): void
    {
        $telemetry = new Telemetry(new ThrowingTelemetry());
        $log = ini_set('error_log', '/dev/null');

        try {
            self::assertNull($telemetry->queryDispatched('mysql', 'SELECT 1'));
            $telemetry->queryServerStarted(null);
            $telemetry->queryReaped(null, null);
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
        }

        $this->addToAssertionCount(1);
    }
}
