<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\McpTasks\WorkflowTaskRunner;

/**
 * Deletes the tasks that expired: those last updated longer ago than
 * `MCP_TASK_TTL_SECONDS`. An expired task already reads as no task; this
 * reclaims its row and cancels its run if it is still running, so
 * `workflow:prune` can delete the run once it settles.
 */
final readonly class PruneCommand
{
    public function __construct(
        private WorkflowTaskRunner $runner,
        private Output $output,
    ) {}

    #[Command('mcp-tasks:prune', description: 'Delete expired MCP tasks and cancel their runs')]
    public function run(): int
    {
        $deleted = $this->runner->prune();
        $this->output->line("Deleted {$deleted} expired MCP task(s).");

        return 0;
    }
}
