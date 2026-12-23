<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\Internal\Wire;
use Kinetis\Workflow\Tests\Fixtures\Failures\GarbledFailureWorkflow;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class FailureMessageTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_an_invalid_and_overlong_failure_message_is_recorded_bounded_and_replayed_identical(string $dialect): void
    {
        $harness = $this->harness($this->database($dialect), ['test.garbled' => GarbledFailureWorkflow::class]);
        $id = (string) $harness->workflows->start(GarbledFailureWorkflow::class);

        $harness->work();
        $harness->workflows->signal($id, 'go');
        $harness->work();

        // The invalid byte substituted, then cut inside the 679th "€".
        $bounded = "bad \u{FFFD} byte " . str_repeat('€', 678);
        self::assertSame(2047, \strlen($bounded));
        self::assertSame([$bounded, $bounded, $bounded, $bounded], $harness->probe->failures, 'live, then replayed, for each step');
        self::assertSame(['garble' => 1, 'garble-tx' => 1], $harness->probe->counts);
        self::assertSame(2, $harness->count("SELECT COUNT(*) AS n FROM kinetis_workflow_steps WHERE run_id = ? AND outcome = 'failed'", $id));

        $status = $harness->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(StepFailed::class, $status->failureClass);
        self::assertSame(Wire::failureMessage(new StepFailed('garble', RuntimeException::class, $bounded)->getMessage()), $status->failureMessage);
        self::assertNoErrors($harness);
    }
}
