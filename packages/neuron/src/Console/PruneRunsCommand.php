<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Console;

use InvalidArgumentException;
use Kinetis\Console\Attributes\Command;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Neuron\Durable\AgentRuns;

/**
 * Deletes settled durable runs, their conversations and their index rows
 * once they are older than --older-than. The age has no default: nothing
 * is retained or pruned automatically.
 */
final readonly class PruneRunsCommand
{
    private const array UNITS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    public function __construct(
        private AgentRuns $runs,
        private Output $output,
    ) {}

    #[Command(
        'neuron:prune-runs',
        description: 'Delete settled durable agent runs and their messages: neuron:prune-runs --older-than=<n>{s,m,h,d}',
    )]
    public function run(CommandArguments $arguments): int
    {
        $age = $arguments->option('older-than') ?? '';

        if (preg_match('/^([1-9][0-9]{0,8})([smhd])$/D', $age, $match) !== 1) {
            throw new InvalidArgumentException(
                '--older-than is required as a whole number and a unit, s, m, h or d: --older-than=30d.',
            );
        }

        $deleted = $this->runs->prune((int) $match[1] * self::UNITS[$match[2]]);
        $this->output->line("Deleted {$deleted} run(s) older than {$age}.");

        return 0;
    }
}
