<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Neuron\Durable\AgentRuns;

/**
 * The durable-run sweeper. Nothing schedules it: the application declares
 * `#[Schedule(everySeconds: 60, command: 'neuron:recover-runs')]` on a
 * class of its own, and `--repair` hourly.
 */
final readonly class RecoverRunsCommand
{
    public function __construct(
        private AgentRuns $runs,
        private Output $output,
    ) {}

    #[Command(
        'neuron:recover-runs',
        description: 'Resume due durable agent runs: neuron:recover-runs [--repair] [--failed]',
    )]
    public function run(CommandArguments $arguments): int
    {
        if ($arguments->hasOption('repair')) {
            $this->output->line("Rewrote the index row of {$this->runs->repair()} run(s).");
        }

        $dispatched = $this->runs->recover($arguments->hasOption('failed'));
        $this->output->line("Dispatched {$dispatched} continuation(s).");

        return 0;
    }
}
