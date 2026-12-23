<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\Workflow\WorkflowEngine;

/**
 * Pushes a continuation for every run that is due with no live lease:
 * waits longer than a delayed job can carry, runs whose worker died, and
 * runs whose job was lost. Nothing schedules it: the application
 * declares `#[Schedule(everySeconds: 60, command: 'workflow:recover')]`
 * on a class of its own.
 */
final readonly class RecoverCommand
{
    public function __construct(
        private WorkflowEngine $engine,
        private Output $output,
    ) {}

    #[Command('workflow:recover', description: 'Push a continuation for every due workflow run with no live lease.')]
    public function run(): int
    {
        $this->output->line("Pushed {$this->engine->recover()} continuation(s).");

        return 0;
    }
}
