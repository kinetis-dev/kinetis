# MCP Tasks

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/mcp-tasks
```
````

`kinetis/mcp-tasks` lets an MCP tool run as a task: the MCP
`io.modelcontextprotocol/tasks` extension, served on top of
{doc}`mcp` and {doc}`workflows`. A client that declares the extension
gets a task handle the moment it calls the tool, while a queue worker
runs the tool as a durable workflow. The client polls `tasks/get` for
the result, answers the tool's questions with `tasks/update`, and may
cancel it with `tasks/cancel`. Use it for a tool that takes longer than
a client waits on one request, or one that has to wait for a person.

A client that does not declare the extension, and every legacy
`2025-06-18` client, calls the same tool inline, exactly as without the
package.

## Mark a tool as a task

```{code-block} php
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\TaskSupport;

// A method on a tool class whose constructor injects $orders.
#[McpTool(name: 'refund_order', description: 'Refund an order once the user approves', task: TaskSupport::Optional)]
public function refund(int $orderId, Elicitation $elicitation): array
{
    $order = $this->orders->find($orderId);

    $answer = $elicitation->elicit('approve', "Refund {$order->total} EUR for order {$orderId}?", [
        'type' => 'object',
        'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200]],
    ]);

    if (!$answer->accepted()) {
        return ['refunded' => false, 'action' => $answer->action->value];
    }

    $this->orders->refund($orderId, $answer->content['reason'] ?? null);

    return ['refunded' => true];
}
```

`task: TaskSupport::Optional` is the whole opt-in: a client without the
extension calls the tool inline. `TaskSupport::Required` runs it only as
a task, and refuses any other call with `-32021` naming the extension.
When the request declares the extension, the call's arguments are
checked against the tool's schema
first: a call that could never run is answered at once with its argument
feedback, as an inline call is, and no task is created. Otherwise the
task is recorded, committed, and its handle returned:

```{code-block} json
{"jsonrpc": "2.0", "id": 1, "result": {"resultType": "task", "taskId": "6f1d9e…", "status": "working", "createdAt": "2026-12-28T10:00:00Z", "lastUpdatedAt": "2026-12-28T10:00:00Z", "ttlMs": 86400000}}
```

The handle is never returned before the task can be found, so the
client's first `tasks/get` already finds it.

## How a task runs

Each task is a run of a `kinetis/workflow` workflow, executed by the
queue workers that run every other workflow (see {doc}`workflows`).
The worker builds a fresh request scope, registers the caller that
started the task on it (see [The caller](#the-caller)), resolves the
tool class from it, and calls the tool with the task's arguments. The
scope is disposed once the job ends.

A tool that asks with `elicit()` waits inside its task: the question is
recorded, the task reads as `input_required` with the question in
`tasks/get`'s `inputRequests`, and the run parks until the client
answers with `tasks/update`. The answer is checked against the question's
schema before it is accepted: one that does not match is `-32602` and
the task keeps waiting. An accepted answer resumes the run on the next
worker. The questions an `elicitAll()` asks are outstanding together:
the client may answer them in one update or over several, and the task
stays `input_required` until every one is answered.

Every resumption replays the tool from the top, as an inline call that
asks is run again from the start with its answers: everything the tool
does before its last `elicit()` runs once per answer. Read and ask
first, and change anything only after the last answer, with an action
that is idempotent on the tool's arguments. A tool that never asks runs
once.

The tool and the client must agree on what was asked, so use a key once
per task: a key answered once is not asked again.

## Status

| Status | When |
|---|---|
| `working` | The task is queued or running and asking nothing, or its cancellation was requested and has not settled yet, even if it was waiting on a question. |
| `input_required` | The tool is waiting for the answer to its `inputRequests`, and no cancellation was requested. |
| `completed` | The tool returned. `result` is its tool result, `isError: true` included: a tool that refuses still completes. |
| `failed` | The tool threw, or the task could not run (see [The caller](#the-caller)). `error` is `-32603 Internal error.`; the exception goes to the application's logger and never to the client. A tool that asked a client unable to answer a form fails with `-32021` instead (see below). |
| `cancelled` | A cancellation reached the tool. |

`tasks/cancel` acknowledges at once and asks the run to stop. It drops
any question the task was waiting on, so the task reads as `working`
until the cancellation settles, and an answer sent after it is ignored.
The tool sees the cancellation at its next `elicit()` or its next
`ProgressReporter::report()`, and the task then reads as `cancelled`. In
a task a report sends no notification: it reads whether the task was
cancelled, so a long tool that reports as it works stops within one
report of `tasks/cancel`. Cancellation is cooperative: a tool that
returns before it reaches either completes, and one that ran its action
before the cancellation arrived has still run it.

A task asks only a client that can answer. Its questions are form
elicitations, so a task started by a client that did not declare form
elicitation fails when its tool asks, with the `-32021` naming
`{"elicitation": {"form": {}}}` that the same call inline answers, and
`tasks/get` shows an `input_required` task only to a request declaring
it.

## The caller

A task belongs to the caller that started it: the request's registered
`CurrentUserInterface` (see {doc}`mcp`'s "Securing the HTTP
transport"). Its row keeps the SHA-256 of that user's class and id, and
`tasks/get`, `tasks/update` and `tasks/cancel` from anyone else answer
`-32602`, as they do for an id that never existed and for an expired
task, so another caller's task cannot be told apart from no task.

The worker that runs the task has no request to authenticate, so it
asks the application for the same user again. Bind a
`Kinetis\McpTasks\TaskUserResolver`:

```{code-block} php
use Kinetis\Http\CurrentUserInterface;
use Kinetis\McpTasks\TaskUserResolver;

final readonly class AppTaskUsers implements TaskUserResolver
{
    public function __construct(private Users $users) {}

    public function resolve(string $class, string|int $id): ?CurrentUserInterface
    {
        return $class === AppUser::class ? $this->users->findActive((int) $id) : null;
    }
}
```

```{code-block} php
:caption: bootstrap.php
$app->bind(TaskUserResolver::class, AppTaskUsers::class);
```

It must return a user of exactly `$class` whose `id()` is `$id`, or
null. With no resolver bound, or when it returns null or anyone else,
the task fails before any tool code runs: a task never runs as an
anonymous caller or as someone other than its owner. Nothing about the
caller but the class and the id is stored, so no token or credential is
kept with a task.

A task started without an authenticated caller (an endpoint with
`MCP_HTTP_PUBLIC=true`, or `mcp:serve` over stdio) runs without one, and
belongs to every anonymous caller: its 128-bit random id is then the
only secret guarding it, as the extension allows. Treat it as a bearer
token.

## Install

`kinetis/mcp-tasks` needs `kinetis/mcp`, `kinetis/workflow` and a queue
worker (see {doc}`workflows`'s requirements). Its table goes on the
database holding the workflow tables, so a task's row and its run commit
together. Copy the stub matching that connection into your `migrations/`
directory with a timestamp prefix, and run `vendor/bin/kinetis migrate`
(see {doc}`migrations`):

```{code-block} text
vendor/kinetis/mcp-tasks/resources/migrations/create_kinetis_mcp_tasks_table.mysql.php.stub
vendor/kinetis/mcp-tasks/resources/migrations/create_kinetis_mcp_tasks_table.pgsql.php.stub
```

A task expires `MCP_TASK_TTL_SECONDS` (one day by default) after its
last update: its creation, a question asked, an answer, a cancellation,
or the tool finishing. An expired task reads as no task. `ttlMs` reports
the same moment, counted from `createdAt` as the extension counts it,
so it grows as the task is updated. Set the TTL longer than the longest
stretch a task runs without asking. `mcp-tasks:prune` deletes expired
tasks' rows and cancels the runs still behind them, such as one waiting
on a question nobody answered; such a run then settles as cancelled.
Schedule it with `workflow:prune`, which deletes the settled runs. Give
`workflow:prune` an age no shorter than `MCP_TASK_TTL_SECONDS`: a
shorter one deletes a finished task's run while the task is still live,
and the task then reads as no task.

```{code-block} sh
vendor/bin/kinetis mcp-tasks:prune
vendor/bin/kinetis workflow:prune --older-than=30d
```

{doc}`appendix-mcp`'s "Tasks" has the wire shapes, and
{doc}`appendix-configuration` every key.

## See also

- {doc}`mcp`: tools, elicitation and the HTTP transport.
- {doc}`workflows`: the runs behind every task, their workers and
  their replay rule.
- {doc}`appendix-mcp`: the tasks wire contract and error codes.
