<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures\Project;

use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Tests\Fixtures\Effects;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('test.crashing')]
final readonly class CrashingWorkflow
{
    public function __construct(private Effects $effects) {}

    public function run(WorkflowContext $wf, string $order): string
    {
        $booked = $wf->transaction('book', function (SqlTransaction $tx) use ($order): string {
            $this->effects->record('book-attempt');
            $tx->execute('INSERT INTO workflow_test_effects (name) VALUES (?)', ['book']);
            $this->effects->crashAt('book');
            $tx->afterCommit(function (): void {
                $this->effects->crashAt('book-committed');
            });

            return "booked {$order}";
        });

        $wf->step('charge', function (): string {
            $this->effects->record('charge');
            $this->effects->crashAt('charge');

            return 'charged';
        });

        return $booked;
    }
}
