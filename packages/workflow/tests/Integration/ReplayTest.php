<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use InvalidArgumentException;
use Kinetis\Workflow\Exception\NondeterministicWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Versions\OrderV1;
use Kinetis\Workflow\Tests\Fixtures\Versions\OrderV2;
use Kinetis\Workflow\Tests\Fixtures\Versions\OrderV3;
use Kinetis\Workflow\Tests\Fixtures\Versions\OrderV4;
use Kinetis\Workflow\Tests\Fixtures\Versions\OrderV5;
use Kinetis\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A deploy that changes a waiting run's code: reordering or removing its
 * recorded calls fails the run before any closure runs, appending a call
 * resumes it, and arguments run() no longer accepts fail it with their
 * own error.
 */
final class ReplayTest extends IntegrationTestCase
{
    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_reordering_recorded_steps_fails_the_run_before_any_closure_runs(string $dialect): void
    {
        $link = $this->database($dialect);
        $id = $this->recordedRun($link);

        $deployed = $this->harness($link, ['test.order' => OrderV2::class]);
        $deployed->workflows->signal($id, 'go');
        $deployed->work();

        $status = $deployed->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(NondeterministicWorkflow::class, $status->failureClass);
        self::assertStringContainsString('recorded step("charge") as call #0, and the code now makes step("ship")', (string) $status->failureMessage);
        self::assertSame([], $deployed->probe->counts);
        self::assertNoErrors($deployed);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_removing_a_recorded_call_fails_the_run_instead_of_completing_it(string $dialect): void
    {
        $link = $this->database($dialect);
        $id = $this->recordedRun($link);

        $deployed = $this->harness($link, ['test.order' => OrderV4::class]);
        $deployed->workflows->signal($id, 'go');
        $deployed->work();

        $status = $deployed->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(NondeterministicWorkflow::class, $status->failureClass);
        self::assertStringContainsString('recorded signal("go") as call #2, and the code no longer reaches it', (string) $status->failureMessage);
        self::assertSame([], $deployed->probe->counts);
        self::assertNoErrors($deployed);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_step_appended_after_the_recorded_calls_resumes_the_run(string $dialect): void
    {
        $link = $this->database($dialect);
        $id = $this->recordedRun($link);

        $deployed = $this->harness($link, ['test.order' => OrderV3::class]);
        $deployed->workflows->signal($id, 'go');
        $deployed->work();

        $status = $deployed->workflows->status($id);
        self::assertSame(WorkflowState::Completed, $status?->state);
        self::assertSame('worker', $status->result);
        self::assertSame(['notify' => 1], $deployed->probe->counts);
        self::assertNoErrors($deployed);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_arguments_that_no_longer_fit_run_fail_the_run_with_their_own_error(string $dialect): void
    {
        $link = $this->database($dialect);
        $id = $this->recordedRun($link);

        $deployed = $this->harness($link, ['test.order' => OrderV5::class]);
        $deployed->workflows->signal($id, 'go');
        $deployed->work();

        $status = $deployed->workflows->status($id);
        self::assertSame(WorkflowState::Failed, $status?->state);
        self::assertSame(InvalidArgumentException::class, $status->failureClass);
        self::assertSame(OrderV5::class . '::run() requires "$customer", which the arguments do not carry.', $status->failureMessage);
        self::assertSame([], $deployed->probe->counts);
        self::assertNoErrors($deployed);
    }

    /**
     * A run of OrderV1 that recorded charge and ship and waits for "go".
     */
    private function recordedRun(\Kinetis\Persistence\Contract\MysqlLink|\Kinetis\Persistence\Contract\PostgresLink $link): string
    {
        $recorded = $this->harness($link, ['test.order' => OrderV1::class]);
        $id = (string) $recorded->workflows->start(OrderV1::class);
        $recorded->work();
        self::assertSame(['charge' => 1, 'ship' => 1], $recorded->probe->counts);
        self::assertSame(WorkflowState::Running, $recorded->workflows->status($id)?->state);

        return $id;
    }
}
