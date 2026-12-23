# Durable agent runs

`kinetis/neuron` runs [Neuron AI](https://github.com/neuron-core/neuron-ai)
agents durably: a request starts a run and gets its run ID back at once,
queue workers execute it, and the run survives worker restarts, deploys
and crashes. A run can wait for a person's approval, an external event or
a point in time, and continues in a worker once the answer arrives or the
time comes.

Neuron owns the run semantics. It checkpoints the run after every node,
records each provider answer and tool result, runs a tool at most once,
and fences every write on the run and its execution attempt. Kinetis
supplies what a persistent worker needs around it: non-blocking MySQL and
Postgres storage for the run and its conversation, a serializer that
decodes only the classes you allow, the queue jobs that carry a run
between processes, and a sweeper that resumes runs nobody is executing.

Nothing runs until the application wires it. Installing `kinetis/neuron`
adds the classes and two console commands, `neuron:recover-runs` and
`neuron:prune-runs`. It creates no table, binds no service and schedules
nothing.

## How a run executes

| Where | What happens |
| --- | --- |
| A request | `AgentRuns::start()` reserves a run ID and pushes a `StartAgentRun` job. `submitApprovalDecisions()`, `submitToolResults()` and `signal()` read the run and push a `ContinueAgentRun` job carrying the answer. No node runs in a request. |
| A queue worker | The job builds the agent from its request scope, gives it the SQL persistence, the serializer, the message store and the lease, runs one segment of the run, and drops the agent. |
| The sweeper | `neuron:recover-runs`, scheduled every minute, pushes a `ContinueAgentRun` for each run whose worker died and whose lease has expired, and for each run whose timer or event wait is due. |

A run's workflow ID, which is also its chat thread, is `agent:` followed
by the key the application chooses, for example `agent:order:123`. It
names a Neuron workflow run and has nothing to do with
`kinetis/workflow`'s workflows ({doc}`workflows`), whose runs have ids of
their own.

(neuron-durable-setup)=

## Set up

The application needs `kinetis/neuron`, a queue backend ({doc}`queue`),
a MySQL or Postgres connection ({doc}`persistence`) and, for the
sweeper, `kinetis/scheduler` ({doc}`scheduler`).

### Create the tables

The package ships one migration stub per dialect,
`create_kinetis_neuron_tables`, creating three tables:

| Table | Holds |
| --- | --- |
| `kinetis_neuron_records` | Neuron's run records: the run's control record, its start event, its checkpoints, provider answers and tool results. |
| `kinetis_neuron_messages` | The conversations, one row per message. |
| `kinetis_neuron_run_index` | One row per workflow ID: where the run stands and when it is next due. |

Copy the stub that matches the connection ({ref}`migrations-package-tables`):

```{code-block} sh
cp vendor/kinetis/neuron/resources/migrations/create_kinetis_neuron_tables.pgsql.php.stub \
   migrations/$(date +%Y%m%d%H%M%S)_create_kinetis_neuron_tables.php
vendor/bin/kinetis migrate
```

### Wire the services

Durable runs need one service, `AgentRuns`. Bind it in `bootstrap.php`:

```{code-block} php
:caption: bootstrap.php

use App\Agents\RefundDecision;
use Kinetis\Container\AppScope;
use Kinetis\Neuron\Durable\AgentRuns;
use Kinetis\Queue\QueueInterface;

return static function (AppScope $app): void {
    $app->bind(AgentRuns::class, static fn (AppScope $app): AgentRuns => AgentRuns::onLink(
        $app->get('db.default'),
        $app->get(QueueInterface::class),
        allowedClasses: [RefundDecision::class],
    ));
};
```

`AgentRuns::onLink()` builds everything durable runs use from the
three things only the application knows: the connection holding the
tables, the queue, and its own classes that runs may carry.

Requests, queue workers, `neuron:recover-runs` and `neuron:prune-runs`
all resolve this one binding. `bootstrap.php` runs in every one of those
processes, which is why the binding lives there. `AgentRuns` and its
parts are application-scoped and hold no run data, so one instance
serves every request and job of a persistent worker. An optional
`leaseSeconds` argument, 300 by default, sets the lease
({ref}`neuron-durable-recovery`).

The package binds nothing itself. An application that installs
`kinetis/neuron` for its providers or tools alone needs no tables and no
sweeper; only the application knows which connection holds the tables;
and the allow list is the application's security decision.

`allowedClasses` lists every class of yours that appears in a run's
start event, in the agent's state, in what your tools return, and in a
message's metadata. Neuron's own classes are always allowed. A record
naming any other class is refused, and no code of that class runs
({ref}`neuron-durable-sensitivity`).

`db.default` is the default connection's pooled client
({doc}`appendix-database`). A run with parallel branches writes from
several Fibers at once, each in its own transaction, so the link must be
a pool, not a single session.

Construct `AgentRuns` with `new` from its parts instead when other code
shares them, such as non-durable Neuron agents using the same
`SqlMessageStore` or `AllowListSerializer`; {doc}`appendix-packages`
lists the parts and their constructors.

### Schedule the sweeper

Declare the schedules on a class of your own and run `schedule:work`
({doc}`scheduler`):

```{code-block} php
namespace App\Console;

use Kinetis\Scheduler\Attributes\Schedule;

#[Schedule(everySeconds: 60, command: 'neuron:recover-runs')]
#[Schedule(cron: '15 * * * *', command: 'neuron:recover-runs', arguments: ['--repair'])]
#[Schedule(cron: '30 3 * * *', command: 'neuron:prune-runs', arguments: ['--older-than=30d'])]
final class AgentSchedules
{
}
```

Each schedule does what no queued job does:

- **Every minute, `neuron:recover-runs`** moves forward the runs no job
  is coming for: a run whose worker died, once its lease has expired; a
  run sleeping until a time that has come; and a run whose event wait
  has expired. It pushes a `ContinueAgentRun` for each. Without it those
  runs stay where they stopped, and the interval sets how soon after a
  run falls due it resumes ({ref}`neuron-durable-recovery`).
- **Hourly, `neuron:recover-runs --repair`** keeps that sweep from
  missing a run. The sweep finds runs through the index table, which is
  only a hint; a row that is missing or wrong hides its run until repair
  rebuilds every row from the run records ({ref}`neuron-durable-index`).
  Its cost grows with the number of runs held, so it runs hourly rather
  than every minute.
- **Nightly, `neuron:prune-runs`** deletes completed, failed and
  abandoned runs older than 30 days, with their conversations. Nothing
  else deletes them. This schedule is optional; leave it out to keep
  every settled run until you prune by hand ({ref}`neuron-durable-prune`).

No schedule resumes failed runs: run `neuron:recover-runs --failed` by
hand once the cause is fixed.

## Write a durable agent

A durable agent is an `NeuronAI\Agent\Agent` subclass that implements
`Kinetis\Neuron\Durable\DurableAgent`. Its one method builds the run's
start event from the JSON input the request passed:

```{code-block} php
namespace App\Agents;

use App\Assistant\Providers;
use App\Orders\Orders;
use Kinetis\Neuron\Durable\DurableAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Workflow\Events\Event;

final class RefundAssistant extends Agent implements DurableAgent
{
    public function __construct(
        private readonly Providers $providers,
        private readonly Orders $orders,
    ) {
        parent::__construct();
    }

    public function startEventFor(array $input): Event
    {
        return new AgentStartEvent([new UserMessage((string) $input['question'])]);
    }

    protected function provider(): AIProviderInterface
    {
        return $this->providers->openAi();
    }

    protected function instructions(): string
    {
        return 'Decide refunds for orders. Ask before you issue one.';
    }

    protected function tools(): array
    {
        return [new FindOrder($this->orders), new IssueRefund($this->orders)->requireApproval()];
    }
}
```

`FindOrder` and `IssueRefund` are the application's own Neuron tools.

The worker resolves the agent from the job's request scope, so its
provider and tools arrive through the constructor and end with the job,
as they end with a request ({ref}`neuron-scope-request`). Do not
register the agent in the application scope. `AgentRuns` sets the
persistence, the serializer, the message store, the lease and the thread
ID before every run; the agent sets none of them.

Parallel branches run concurrently under Neuron's `AsyncBranchRunner`,
which runs on the Revolt loop: set it with `setBranchRunner()` in the
constructor.

## Start a run

```{code-block} php
namespace App\Agents;

use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Post;
use Kinetis\Neuron\Durable\AgentRuns;

final readonly class RefundController
{
    public function __construct(private AgentRuns $runs) {}

    /** @return array{runId: string} */
    #[Post('/orders/{orderId}/refund-assistant')]
    public function start(string $orderId, #[Body] Question $question): array
    {
        return ['runId' => $this->runs->start(RefundAssistant::class, "order:{$orderId}", [
            'question' => $question->text,
        ])];
    }
}
```

`start()` returns the run's ID before anything has run: the run exists
once a worker takes the job. The input must be JSON values, which is what
a queue payload holds ({doc}`queue`).

A key holds one run at a time. While a run holds it, whatever its state,
`start()` throws Neuron's `RunInFlightException`, whose message says how
to settle that run: answer it, abandon it, or acknowledge a retained
completion. Every later turn of a conversation is a new run on the same
key, with an ID of its own, and sees the conversation so far.

(neuron-durable-follow)=

## Follow a run

Every method below takes the key and acts on the run that holds it now.
The run ID tells which run that is: while the run `start()` created holds
the key, the snapshot's `runId` equals the ID `start()` returned. Return
the ID to the client, as the controller above does, and have the client
send it back with each poll.

`AgentRuns::inspect($key)` returns Neuron's `WorkflowRunSnapshot` as the
database holds it now, or null when no run holds the key. Poll it; durable
runs are not streamed to the browser ({ref}`neuron-browser-stream`
streams a run that executes inside the request).

| Snapshot | Meaning |
| --- | --- |
| null | No run holds the key: the job has not run yet, or the run completed and was released, was abandoned, or was pruned. |
| `status` `Running` | A worker is executing it, or a dead worker's lease has not expired yet. |
| `status` `Suspended` | It waits; `interrupt` says for what: an `ApprovalRequest`, a `ToolResultsRequest`, a `WaitForEventRequest` or a `SleepUntilRequest`. |
| `status` `Failed` | A segment threw; the job's retries continue it, and it stays failed once they are exhausted ({ref}`neuron-durable-recovery`). |
| `status` `Completed` | It finished and its outcome is retained until acknowledged. |

A snapshot whose `runId` differs from the client's ID belongs to a later
run on the key.

`AgentRuns::conversation($key)` returns the key's conversation, every
run on it included, oldest first; the last message is the latest answer.

By default Neuron releases a run's records when it completes, so a
completed run reads as null, like a run whose job has not run yet. A
client that polls between the two cannot tell them apart. An agent that
calls `retainCompletionUntilAcknowledged()` in its constructor keeps its
completed run until the application acknowledges it with the run's ID:

```{code-block} php
$key = "order:{$orderId}";
$run = $this->runs->inspect($key);

if ($run?->runId === $runId && $run->status === WorkflowStatus::Completed) {
    $messages = $this->runs->conversation($key);
    $answer = end($messages)?->getContent();
    // Record the answer, then release the key for the next turn.
    $this->runs->acknowledge($key, $runId);
}
```

`WorkflowStatus` is `NeuronAI\Workflow\WorkflowStatus`. `acknowledge()`
releases only the completed run it names: Neuron throws a
`WorkflowRefusedException` when another run holds the key, none does, or
the run has not completed.

## Approve tool calls

A tool that requires approval suspends the run with an `ApprovalRequest`
before it runs. Answer it from a request:

```{code-block} php
$run = $this->runs->inspect($key);

$this->runs->submitApprovalDecisions($key, [
    $run->interrupt->getActions()[0]->id => 'approve',
]);
```

Each decision is keyed by the action's tool call ID and is `'approve'`,
`'reject'`, `['reject', 'a reason the model sees']` or `'cancel'`, as
Neuron's `ApprovalTranslator` accepts them. The request validates the
decisions and pushes them; a worker runs the approved tool and continues
the turn. `submitToolResults($key, $results)` delivers the results of
deferred tools the same way. Both throw `InputTranslationException` when
the run is not waiting for that input or an entry names a tool call the
run does not wait on. Until a worker takes the continuation, `inspect()` still shows the
run suspended.

## Wait for an event or a time

A node of the agent can suspend the run until an external event, with an
optional deadline, or until a time:

```{code-block} php
$payload = $this->awaitEvent('payment-confirmed', new DateTimeImmutable('+2 days'));
// null when the wait expired

$this->sleepUntil(new DateTimeImmutable('+3 days'));
```

`AgentRuns::signal($key, 'payment-confirmed', $payload)` delivers the
event from a request, a webhook for example. A signal that arrives once
the deadline is due throws `InputTranslationException`, and the wait
expires. The first sweep after a sleep ends or an event wait expires
resumes the run.

(neuron-durable-recovery)=

## Recovery

Every job writes the run's index row before it executes the run, with
the run due when its lease expires. A worker killed mid-run, by a deploy,
the memory limit or a crash, leaves that row due:

1. The queue redelivers the start job once its visibility timeout passes.
   The start's reserved run ID makes Neuron recover that same run from
   its last checkpoint once the lease has expired; before then the job is
   acknowledged and the sweeper resumes the run after expiry. Recovery
   needs the run's records: a run that completes without retention
   releases them, so a start redelivered after that, by a worker killed
   between completion and the queue's acknowledgement for example, begins
   a fresh run under the same run ID, and the provider and tools run
   again. An agent whose turns have side effects closes this window with
   `retainCompletionUntilAcknowledged()` and `AgentRuns::acknowledge()`
   ({ref}`neuron-durable-follow`).
2. The sweeper pushes a `ContinueAgentRun` for every running run whose
   lease has expired, at most 100 per call. Each dispatched run is not
   due again until a lease later.

A recovered run keeps its conversation, reuses every recorded provider
answer and tool result, and repeats no completed step. A tool call that
was running when the worker died is not run again: the model receives
Neuron's "interrupted before its result was recorded" result and decides
what to do.

That is the safe-resume rule: a custom node with a side effect must wrap
it in `memoize()`, or the effect repeats when the node runs again after a
crash.

A segment that throws, a provider outage for example, marks the run
`Failed`, and its job throws so the queue retries it with its backoff.
Every job `AgentRuns` pushes allows five attempts; each retry continues
the failed run. A start's retry recovers it through the reserved run ID.
A continuation's failed segment had already claimed a later attempt of
the run, so each retry is refused as stale. A continuation refused as
stale while its run is the same run, failed at a later attempt than the
job's, resumes the run, whether it is the failed delivery's retry or a
late duplicate of an older continuation: the answer the failed segment
accepted stays with the run, and the steps and tool results it recorded
are reused. Only one resume of a failed attempt wins. A run whose
attempts are exhausted stays `Failed`.
`neuron:recover-runs --failed` also resumes failed runs, up to the same
batch; run it by hand once the cause is fixed, since a schedule would
retry a run that keeps failing on every call.

### Lease and clocks

`AgentRuns` gives every run a lease of 300 seconds; its last constructor
argument sets another. Neuron renews the lease at every step it commits,
and at every provider answer or tool result it records once half of the
lease has passed, so keep the lease above the longest stretch between two
of those: the slowest provider call or tool call. A shorter lease lets
the sweeper resume a run that is merely slow.

A lease written with one worker's `time()` is judged with another's, so
keep the workers' clocks synchronized, as for {doc}`queue-sql`'s
visibility timeout.

### What a worker does with a refusal

Neuron refuses a job whose run moved on with a `WorkflowRefusedException`
and a stable reason. The worker routes on the reason:

| Reason | Outcome |
| --- | --- |
| `Executing`, `RunInFlight` | Acknowledged: another worker holds the run, or a dead worker's lease is still fresh, and the sweeper resumes it once the lease expires. |
| `StaleRun`, `StaleAttempt`, `NotAwaited`, `Completed`, `NoRun` | Acknowledged: the job is obsolete, a duplicate delivery for example. The one exception is a continuation refused as stale while its run is failed at a later attempt, which resumes the run ({ref}`neuron-durable-recovery`). |
| `Conflict` | Thrown: the queue retries the job with its backoff. |

A deadlock or lock-wait timeout in the database fails the segment like
any other error, and the retry continues the run.

(neuron-durable-index)=

## The run index

The index row tells the sweeper which runs to look at and prune which
runs are old. It is only a hint: before acting, both read the run itself
and act on what Neuron holds. A row that disagrees is rewritten, and a
row whose run never started is deleted. A lost or wrong row delays
recovery; it never makes a run execute twice.

`neuron:recover-runs --repair` lists every `agent:` workflow ID in the
records table, page by page, and rewrites its row before the sweep.
Schedule it hourly; its cost grows with the number of runs held.

## Abandon a run

`AgentRuns::abandon($key)` discards the run holding the key and frees
the key for the next `start()`. It returns false when no run holds the
key. It is fenced on the run and attempt it read: Neuron throws a
`WorkflowRefusedException` for a completed run, which `acknowledge()`
releases instead, and for a run under a fresh lease. The conversation
stays until it is pruned. A run
that waits for a tool call's approval still has that call in its
conversation, and the next run on the key answers it as interrupted.

(neuron-durable-prune)=

## Delete old runs

`neuron:prune-runs --older-than=<n><unit>` deletes the completed, failed
and abandoned runs whose index row was last written longer ago than the
age, with their conversations and index rows. The unit is `s`, `m`, `h`
or `d`, and the option has no default:

```{code-block} sh
vendor/bin/kinetis neuron:prune-runs --older-than=30d
```

A running or suspended run is never deleted, whatever its age. Each
deletion goes through Neuron's fenced `acknowledge()` or `abandon()`, so
a run that changed since prune read it stays, and a conversation is
kept when a new run holds its key. Prune works in batches of 100 and
prints how many runs it deleted.

(neuron-durable-sensitivity)=

## Data and limits

The records and messages tables hold the conversations, tool inputs and
tool results: treat them with the sensitivity of the application's own
messages. Encryption at rest is the database's job. Pruning removes both.
No credential is stored; providers and tools are built in the worker.

Neuron's serializer contract is that whoever can write the store can run
code in the workers. `AllowListSerializer` closes that for objects: it
instantiates only the listed classes and refuses a record naming any
other, without running a constructor, a magic method or a destructor of
that class.

| Limit | Value |
| --- | --- |
| A record or a message, base64-encoded | 16 MiB; a larger one throws rather than being truncated. `max_allowed_packet` must exceed it: MySQL's default of 64 MiB does; MariaDB's default of 16 MiB does not and must be raised, to 64 MiB for example. |
| A key, with its `agent:` prefix | 255 characters, Neuron's limit for a workflow ID. |
| A message ID | 255 characters. |
