<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/mcp-tasks</strong>
  <br>
  <strong>MCP tasks for Kinetis, run as durable workflows by queue workers</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/mcp-tasks"><img src="https://img.shields.io/packagist/v/kinetis/mcp-tasks?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/mcp-tasks"><img src="https://img.shields.io/packagist/dt/kinetis/mcp-tasks" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/mcp-tasks"><img src="https://img.shields.io/packagist/php-v/kinetis/mcp-tasks" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/mcp-tasks"><img src="https://img.shields.io/packagist/l/kinetis/mcp-tasks" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Lets a [`kinetis/mcp`](https://github.com/kinetis-dev/mcp) tool run as a
task of the MCP `io.modelcontextprotocol/tasks` extension. A call from a
client that declares the extension is answered at once with a task
handle; a [`kinetis/workflow`](https://github.com/kinetis-dev/workflow)
run executes the tool on a queue worker, as the caller who started it;
the client polls `tasks/get`, answers the tool's questions with
`tasks/update`, and may `tasks/cancel` it.

```php
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\TaskSupport;

#[McpTool(name: 'refund_order', description: 'Refund an order once the user approves', task: TaskSupport::Optional)]
public function refund(int $orderId, Elicitation $elicitation): array
{
    $answer = $elicitation->elicit('approve', "Refund order {$orderId}?", ['type' => 'object', 'properties' => []]);

    if (!$answer->accepted()) {
        return ['refunded' => false];
    }

    $this->orders->refund($orderId);

    return ['refunded' => true];
}
```

The same tool runs inline for a client without the extension; declared
`TaskSupport::Required`, it is refused with `-32021` instead. In a task,
`elicit()` parks the task as `input_required` until `tasks/update`
answers it, and every continuation replays the tool from the top, so
everything before its last `elicit()` runs more than once.

A task started by an authenticated caller runs as that caller. Bind a
`Kinetis\McpTasks\TaskUserResolver` that finds the user again by class
and id; without one, or when it finds none, the task fails before any
tool code runs.

## The tasks need a table

Copy the stub matching the database connection into your
[`kinetis/migrations`](https://github.com/kinetis-dev/migrations)
`migrations/` directory with a timestamp prefix, next to the
`kinetis/workflow` tables, and run `vendor/bin/kinetis migrate`:

```text
vendor/kinetis/mcp-tasks/resources/migrations/create_kinetis_mcp_tasks_table.mysql.php.stub
vendor/kinetis/mcp-tasks/resources/migrations/create_kinetis_mcp_tasks_table.pgsql.php.stub
```

```sh
vendor/bin/kinetis mcp-tasks:prune   # delete expired tasks and cancel their runs; schedule it
```

## Configuration

| Key | Default | Purpose |
| --- | --- | --- |
| `MCP_TASK_TTL_SECONDS` | `86400` | How long a task lives after its last update; an expired task reads as no task. |

The table is on the connection `WORKFLOW_DB_CONNECTION_NAME` names, the
one holding the workflow runs.

## Installation

```sh
composer require kinetis/mcp-tasks
```

Requires PHP 8.5 or 8.6, [`kinetis/mcp`](https://github.com/kinetis-dev/mcp)
and [`kinetis/workflow`](https://github.com/kinetis-dev/workflow), with a
queue worker running. Full documentation:
[kinetis.dev/docs/mcp-tasks.html](https://kinetis.dev/docs/mcp-tasks.html).

## License

MIT. See [LICENSE](LICENSE).
