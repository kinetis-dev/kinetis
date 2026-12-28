<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\McpTasks\TaskStore;

/**
 * Deletes the tasks that expired: those last updated longer ago than
 * `MCP_TASK_TTL_SECONDS`. An expired task already reads as no task; this
 * reclaims its row. The workflow runs behind them are pruned by
 * `workflow:prune`.
 */
final readonly class PruneCommand
{
    public function __construct(
        private TaskStore $store,
        private Output $output,
    ) {}

    #[Command('mcp-tasks:prune', description: 'Delete expired MCP tasks')]
    public function run(): int
    {
        $deleted = $this->store->prune();
        $this->output->line("Deleted {$deleted} expired MCP task(s).");

        return 0;
    }
}
