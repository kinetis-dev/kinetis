<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Failures;

use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\Tests\Fixtures\Probe;
use Kinetis\Workflow\WorkflowContext;
use LogicException;
use RuntimeException;

/**
 * A step and a transaction step that throw a message with an invalid
 * byte, longer than a recorded message keeps. Each StepFailed message
 * the run sees goes into $probe->failures; after a signal the run lets
 * the step's StepFailed escape.
 * The test registers it as "test.garbled"; discovery never sees it.
 */
final readonly class GarbledFailureWorkflow
{
    public const string MESSAGE_HEAD = "bad \xFF byte ";

    public function __construct(private Probe $probe) {}

    public static function message(): string
    {
        return self::MESSAGE_HEAD . str_repeat('€', 1000);
    }

    public function run(WorkflowContext $wf): never
    {
        $failure = null;

        try {
            $wf->step('garble', function (): never {
                $this->probe->call('garble');

                throw new RuntimeException(self::message());
            });
        } catch (StepFailed $failed) {
            $this->probe->failures[] = $failed->failureMessage;
            $failure = $failed;
        }

        try {
            $wf->transaction('garble-tx', function (SqlTransaction $tx): never {
                $this->probe->call('garble-tx');

                throw new LogicException(self::message());
            });
        } catch (StepFailed $failed) {
            $this->probe->failures[] = $failed->failureMessage;
        }

        $wf->awaitSignal('go');

        throw $failure ?? new LogicException('The step did not fail.');
    }
}
