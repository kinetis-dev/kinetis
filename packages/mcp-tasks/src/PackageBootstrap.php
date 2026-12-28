<?php

declare(strict_types=1);

namespace Kinetis\McpTasks;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Mcp\McpTaskRunner;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Workflow\Workflows;
use LogicException;
use Psr\Log\LoggerInterface;

/**
 * Declared via `extra.kinetis`: binds the McpTaskRunner kinetis/mcp looks
 * for, so installing this package is what lets a tool declared
 * `#[McpTool(task: TaskSupport::Optional)]` or `TaskSupport::Required`
 * run as a task.
 *
 * The tasks' table sits on the connection kinetis/workflow keeps its runs
 * on, `WORKFLOW_DB_CONNECTION_NAME` (the default connection when unset),
 * so a task's row and its run commit in one transaction. A task expires
 * `MCP_TASK_TTL_SECONDS` after its last update.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $app->bind(TaskStore::class, static function (AppScope $app) use ($config): TaskStore {
            $connection = $config->string('WORKFLOW_DB_CONNECTION_NAME', '');
            $connection = $connection === '' ? 'default' : $connection;

            if (!$app->has("db.{$connection}")) {
                throw new LogicException(
                    "kinetis/mcp-tasks keeps its tasks on the \"{$connection}\" database connection, with the workflow runs, and \"db.{$connection}\" is not bound.",
                );
            }

            $link = $app->get("db.{$connection}");

            if (!$link instanceof MysqlLink && !$link instanceof PostgresLink) {
                throw new LogicException("\"db.{$connection}\" must be a MySQL or Postgres link, got " . get_debug_type($link) . '.');
            }

            /** @var LoggerInterface $logger */
            $logger = $app->get(LoggerInterface::class);

            return new TaskStore($link, $logger, $config->int('MCP_TASK_TTL_SECONDS', 86_400));
        });

        $app->bind(WorkflowTaskRunner::class, static function (AppScope $app): WorkflowTaskRunner {
            /** @var Workflows $workflows */
            $workflows = $app->get(Workflows::class);
            /** @var TaskStore $store */
            $store = $app->get(TaskStore::class);

            return new WorkflowTaskRunner($workflows, $store);
        });

        $app->bind(McpTaskRunner::class, static function (AppScope $app): McpTaskRunner {
            /** @var WorkflowTaskRunner $runner */
            $runner = $app->get(WorkflowTaskRunner::class);

            return $runner;
        });
    }
}
