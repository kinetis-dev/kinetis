<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Mcp\McpTaskRunner;
use Kinetis\McpTasks\PackageBootstrap;
use Kinetis\McpTasks\TaskStore;
use Kinetis\McpTasks\WorkflowTaskRunner;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The bindings kinetis/mcp finds: the task runner, and the store on the
 * workflow tables' connection.
 */
final class PackageBootstrapTest extends TestCase
{
    public function test_it_binds_the_runner_kinetis_mcp_looks_for(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));

        self::assertTrue($app->has(McpTaskRunner::class));
        self::assertTrue($app->has(TaskStore::class));
        self::assertTrue($app->has(WorkflowTaskRunner::class), 'mcp-tasks:prune needs it');
    }

    public function test_the_store_needs_the_workflow_connection(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['WORKFLOW_DB_CONNECTION_NAME' => 'tasks']));
        $app->boot();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"db.tasks" is not bound');

        $app->get(TaskStore::class);
    }
}
