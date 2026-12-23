<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\WorkflowContext;
use LogicException;

#[Workflow('test.refused-transaction')]
final readonly class RefusedTransactionWorkflow
{
    public function run(WorkflowContext $wf): string
    {
        try {
            $wf->transaction('reserve', static function (SqlTransaction $tx): never {
                $tx->execute('INSERT INTO workflow_test_effects (name) VALUES (?)', ['reserve']);

                throw new LogicException('out of stock');
            });
        } catch (StepFailed $failed) {
            return "{$failed->failureClass}: {$failed->failureMessage}";
        }

        return 'reserved';
    }
}
