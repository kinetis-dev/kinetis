<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Workflow\Internal\RunLease;
use Kinetis\Workflow\Internal\StepKind;
use Kinetis\Workflow\Internal\StepOutcome;
use Kinetis\Workflow\Internal\StepRecord;
use Kinetis\Workflow\Internal\WorkflowStore;
use Kinetis\Workflow\Tests\Fixtures\RecordingQueue;
use Kinetis\Workflow\WorkflowContext;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a replay makes of recorded steps, before any statement runs.
 */
final class WorkflowContextTest extends TestCase
{
    public function test_a_replayed_now_returns_the_recorded_time(): void
    {
        $now = $this->context(new StepRecord(0, StepKind::Now, '', StepOutcome::Ok, '2026-12-01T10:00:00.123456+00:00', null, null, 0, null))->now();

        self::assertSame('2026-12-01T10:00:00.123456+00:00', $now->format('Y-m-d\TH:i:s.uP'));
    }

    public function test_a_replayed_now_without_a_recorded_time_is_refused(): void
    {
        $context = $this->context(new StepRecord(0, StepKind::Now, '', StepOutcome::Ok, null, null, null, 0, null));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Run "run-1" recorded a now() step at 0 without a time.');

        $context->now();
    }

    private function context(StepRecord $record): WorkflowContext
    {
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::never())->method('execute');
        $link->expects(self::never())->method('beginTransaction');

        return new WorkflowContext(
            new WorkflowStore($link, new RecordingQueue(), new NullLogger()),
            new RunLease('run-1', str_repeat('a', 32)),
            [0 => $record],
            false,
            300,
            0,
        );
    }
}
