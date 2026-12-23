<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Console;

use InvalidArgumentException;
use Kinetis\Console\Attributes\Command;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Workflow\WorkflowEngine;

/**
 * Deletes completed and failed runs, with their steps and signals, once
 * they settled longer ago than --older-than. The age has no default:
 * nothing is pruned automatically.
 */
final readonly class PruneCommand
{
    private const array UNITS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    public function __construct(
        private WorkflowEngine $engine,
        private Output $output,
    ) {}

    #[Command('workflow:prune', description: 'Delete settled workflow runs: workflow:prune --older-than=<n>{s,m,h,d}')]
    public function run(CommandArguments $arguments): int
    {
        $age = $arguments->option('older-than') ?? '';

        if (preg_match('/^([1-9][0-9]{0,8})([smhd])$/D', $age, $match) !== 1) {
            throw new InvalidArgumentException(
                '--older-than is required as a whole number and a unit, s, m, h or d: --older-than=30d.',
            );
        }

        $deleted = $this->engine->prune((int) $match[1] * self::UNITS[$match[2]]);
        $this->output->line("Deleted {$deleted} run(s) settled more than {$age} ago.");

        return 0;
    }
}
