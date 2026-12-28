# Workflows

````{note}
Not part of core. Install it separately:

```{code-block} sh
composer require kinetis/workflow
```
````

`kinetis/workflow` runs a multi-step business process written as one
method, durably. Each step's result is recorded in MySQL or Postgres as
it completes, so the process survives worker crashes, deploys and waits
of days: a worker that picks it up again replays the method from the
top, gets every recorded result back without running its step again,
and continues from the first step that has not completed.

Use a workflow for:

- a process that calls several external services in order, such as
  charge, then ship, then notify;
- a durable wait: a reminder in three days unless the customer
  confirms, or an approval that waits for a signal until a deadline;
- compensation written as an ordinary `try`/`catch`;
- retrying a failed step without repeating the steps before it.

Workflows run in the {doc}`queue` workers you already run. A request
starts, signals or cancels a run; no workflow code runs in the request.

## Write a workflow

A workflow is a class marked `#[Workflow]` whose `run()` method takes a
`WorkflowContext` first, followed by its arguments:

```{code-block} php
namespace App\Orders;

use DateInterval;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('order.fulfil')]
final readonly class FulfilOrder
{
    public function __construct(private Payments $payments, private Shipping $shipping) {}

    public function run(WorkflowContext $wf, string $orderId): string
    {
        $charge = $wf->step('charge', fn () => $this->payments->charge($orderId, key: $wf->stepKey()));

        try {
            $label = $wf->step('ship', fn () => $this->shipping->createLabel($orderId), maxAttempts: 5);
        } catch (StepFailed $e) {
            $wf->step('refund', fn () => $this->payments->refund($charge));
            throw $e;
        }

        $confirmed = $wf->awaitSignal('delivered', timeout: new DateInterval('P14D'));

        if ($confirmed === null) {
            $wf->step('escalate', fn () => $this->shipping->escalate($orderId));
        }

        return $label;
    }
}
```

The name in `#[Workflow]` is what a run stores to find the class again,
so the class can be renamed or moved without breaking runs in progress.
Discovery finds workflow classes in your application and in installed
packages' scan roots, the way it finds commands and listeners, and
`kinetis build` compiles them ({doc}`cli`). Two classes with one name
fail the build.

A worker builds the class from the job's request scope, so its
constructor dependencies arrive the way a job handler's do and end
with the job ({doc}`container`).

### What the context records

Everything that must come out the same on every replay goes through the
context:

| Call | Records | On replay |
| --- | --- | --- |
| `step($name, $fn, maxAttempts: 1)` | `$fn`'s return value | Returns the value; `$fn` does not run. |
| `transaction($name, $fn)` | `$fn`'s return value, in the transaction `$fn` writes through | Returns the value; `$fn` does not run. |
| `sleep($until)` | the wake time | Returns once the time has come. |
| `awaitSignal($name, timeout: null)` | the signal's payload, or null on timeout | Returns the payload or null. |
| `now()` | the current time | Returns the recorded time. |

`stepKey()`, called inside a `step()` or `transaction()` closure,
returns `<run id>:<position>`: the same on every attempt and every
replay of that step, and different for every other step and run. Pass
it as the idempotency key of an external call, as `charge` does above.

Everything else in `run()` runs again on every replay. Keep reads of the
clock, random values and external state inside a step, so a replay sees
what the first run saw. A context call inside a step's closure throws
`LogicException`, which counts as the closure failing: the step retries
it and then fails with `StepFailed`.

In the wrong version each replay computes a different value, so the
run takes another path; the right version gets back what the first run saw:

```{code-block} php
// Wrong: every replay computes another deadline and another coupon.
$deadline = new DateTimeImmutable('+3 days');
$coupon = random_int(1000, 9999);

// Right: the clock is recorded, and the random value is drawn in a step.
$deadline = $wf->now()->modify('+3 days');
$coupon = $wf->step('coupon', fn () => random_int(1000, 9999));
```

Recorded values are JSON values: null, bools, ints, finite floats,
UTF-8 strings and arrays of those. A step returning anything else, an
object for example, fails as if it had thrown. A `run()` returning
anything else settles the run as failed.

## Set up

The application needs `kinetis/workflow`, a MySQL or Postgres connection
({doc}`persistence`), a queue ({doc}`queue`) with a running
`queue:work`, and, for the wake-ups described below, `kinetis/scheduler`
({doc}`scheduler`).

### Create the tables

The package ships one {doc}`migrations` stub per dialect,
`create_kinetis_workflow_tables`, creating three tables:

| Table | Holds |
| --- | --- |
| `kinetis_workflow_runs` | One row per run: its workflow, arguments, status, when it is next due, its lease, and its result or failure. |
| `kinetis_workflow_steps` | One row per recorded context call of a run, keyed by the run and the call's position. |
| `kinetis_workflow_signals` | The signals sent to runs, in arrival order, each marked once a run consumes it. |

Copy the stub that matches the connection ({ref}`migrations-package-tables`):

```{code-block} sh
cp vendor/kinetis/workflow/resources/migrations/create_kinetis_workflow_tables.pgsql.php.stub \
   migrations/$(date +%Y%m%d%H%M%S)_create_kinetis_workflow_tables.php
vendor/bin/kinetis migrate
```

### Configure

Installing the package binds `Workflows` and the engine the workers use.
They are built on first use, from these keys:

| Key | Default | Purpose |
| --- | --- | --- |
| `WORKFLOW_DB_CONNECTION_NAME` | `default` | The database connection holding the tables: the `DB_*` keys for `default`, `DB_{NAME}_*` for any other name. |
| `WORKFLOW_QUEUE` | `default` | The queue name continuation jobs are pushed to. A `queue:work` must watch it. |
| `WORKFLOW_LEASE_SECONDS` | `300` | The run lease ([The lease](#the-lease)). |

Continuations go to the bound queue (`QUEUE_CONNECTION`). Step retries
wait the queue worker's schedule over `QUEUE_RETRY_BASE_DELAY_SECONDS`
({doc}`queue`).

With `kinetis/queue-sql` on the same database as the tables, every
continuation job is written in the transaction that records the run, the
signal or the wait, and commits or rolls back with it. With any other
queue, or a SQL queue on another database, the job is pushed once that
transaction has committed.

(workflows-schedule)=
### Schedule recovery and pruning

Declare the schedules on a class of your own and run `schedule:work`
({doc}`scheduler`):

```{code-block} php
namespace App\Console;

use Kinetis\Scheduler\Attributes\Schedule;

#[Schedule(everySeconds: 60, command: 'workflow:recover')]
#[Schedule(cron: '30 3 * * *', command: 'workflow:prune', arguments: ['--older-than=30d'])]
final class WorkflowSchedules
{
}
```

- **`workflow:recover`** pushes a continuation for every run that is
  due and not leased to a live worker: a sleep or a signal timeout
  longer than a delayed job carries, a run whose worker died once its
  lease expires, and a run whose job was lost. It never trusts that
  a job already exists, so a run may get a second job, which does
  nothing. Without it, those runs stay where they stopped; the interval
  sets how late after its due time such a run resumes.
- **`workflow:prune --older-than=<n><unit>`** deletes completed and
  failed runs that settled longer ago than the age, with their steps
  and signals. The unit is `s`, `m`, `h` or `d`, and the option has no
  default. A running run is never deleted. This schedule is optional;
  without it, settled runs stay.

Both are one-shot commands; nothing runs them unless you schedule them.

## Start, signal, cancel and read a run

Inject `Kinetis\Workflow\Workflows`:

```{code-block} php
namespace App\Orders;

use Kinetis\Http\Attributes\Post;
use Kinetis\Workflow\Workflows;

final readonly class OrderController
{
    public function __construct(private Workflows $workflows) {}

    /** @return array{run: string} */
    #[Post('/orders/{orderId}/fulfil')]
    public function fulfil(string $orderId): array
    {
        $id = $this->workflows->start(FulfilOrder::class, ['orderId' => $orderId], id: "order:{$orderId}");

        return ['run' => $id->value];
    }

    #[Post('/orders/{orderId}/delivered')]
    public function delivered(string $orderId): void
    {
        $this->workflows->signal("order:{$orderId}", 'delivered', ['at' => date(DATE_ATOM)]);
    }
}
```

- `start()` records the run and pushes its first job. The arguments
  are `run()`'s parameters after the context, keyed by name, and follow
  the queue's rule for job arguments ({doc}`queue`): JSON values, plus a
  backed enum or a `DateTimeImmutable` where the parameter declares
  exactly that type. Without an id a random one is generated. A start
  with an id that a run already has returns that id and does nothing
  else, without comparing the arguments, so a retried request starts
  one run.
- `signal()` buffers a signal for the run and wakes it. A run waiting
  in `awaitSignal()` for that name consumes it; one that waits for it
  later finds it buffered. Signals of one name are consumed in the order
  they arrived, each once. The payload is an array of JSON values.
  Signalling a run that does not exist or has settled throws
  `WorkflowNotRunning`.
- `cancel()` marks the run and wakes it, however long it was waiting.
  At its next context call the run sees `WorkflowCancelled`, once, so a
  `catch` can compensate. A run that lets it escape settles as failed;
  one that catches it and returns completes. `cancel()` returns false
  for a run that does not exist or has settled. Work that makes no
  context call for a long time calls `$wf->stopIfCancelled()` between
  its pieces: it reads whether the run was cancelled, records nothing,
  and when it was, throws `WorkflowCancelled` for good. Every later call
  throws it again, and the run settles as failed with it however
  `run()` ends, even before it has replayed its recorded calls.
- `status()` returns the run's state, `Running`, `Completed` or
  `Failed`, what `run()` returned, and the class and message of what
  escaped it, or null for an unknown id.

### Inside a transaction

Pass `on:` to `start()`, `signal()` or `cancel()` to write in a
transaction you hold on the workflow tables' database:

```{code-block} php
$guard->transaction($db, function (SqlTransaction $tx) use ($order): void {
    $tx->execute('INSERT INTO orders (id, total) VALUES (?, ?)', [$order->id, $order->total]);
    $this->workflows->start(FulfilOrder::class, ['orderId' => $order->id], id: "order:{$order->id}", on: $tx);
});
```

`$guard` is the request's `TransactionGuard` and `$db` the link of the
connection holding the tables. The run, and with `kinetis/queue-sql`
its job, commit or roll back with the order. A Fiber that holds a transaction must pass it: the
connection's pool refuses that Fiber's other statements
({doc}`persistence`).

## Replay and deploys

A worker replays `run()` from the top on every job. The Nth context
call gets the Nth recorded result, and each recorded call stores its
kind and name. When the code now makes a different call at a recorded
position, the run settles as failed with `NondeterministicWorkflow`
before any closure of the changed code runs. Removing a recorded call
fails the run the same way: a `run()` that returns or throws before
reaching every recorded call settles as failed, not with its outcome.
The one exception is a run stopped by `stopIfCancelled()`, which settles
as failed with `WorkflowCancelled` wherever it stopped.

That makes the deploy rule:

- **Keep** every call a waiting run has recorded, in its order, with
  its kind and name.
- **Add** new calls after them: a run that resumes past its recorded
  calls runs the new ones.
- **Default** every parameter added to `run()`: a waiting run resumes
  with the arguments it started with, and a missing required one fails
  it.
- **Rename the workflow** (a new `#[Workflow]` name on a new class) for
  a change that reorders or removes calls, and keep the old class until
  its runs have settled.

For a workflow that charges and then ships, a step appended after the
recorded calls is safe; one inserted between them fails every waiting run
with `NondeterministicWorkflow`:

```{code-block} php
$wf->step('charge', fn () => $this->payments->charge($orderId, key: $wf->stepKey()));
$wf->step('ship', fn () => $this->shipping->createLabel($orderId));

$wf->step('notify', fn () => $this->shipping->notify($orderId)); // safe: after the recorded calls
// $wf->step('fraud-check', ...) between 'charge' and 'ship' would be unsafe
```

A changed closure body under the same step name is not detected: a
replay returns the old step's recorded result, and a step that has not
run yet runs the new body. Change what a step does under a new name.

## Delivery

- **`transaction()` steps are exactly once** when `$fn` writes through
  the transaction it receives, to the workflow tables' database: the
  step's record commits in that same transaction, so the writes and the
  record commit together or not at all. Writes anywhere else, another
  database or an external service, are not covered.

  ```{code-block} php
  use Kinetis\Persistence\Contract\SqlTransaction;

  $wf->transaction('mark-paid', function (SqlTransaction $tx) use ($orderId): void {
      $tx->execute('UPDATE orders SET status = ? WHERE id = ?', ['paid', $orderId]);
  });
  ```

- **`step()` is at least once.** A worker that dies after `$fn`
  returned and before its result was recorded leaves the step to run
  again. Make the external call idempotent, with `stepKey()` as its key.
- A run is executed by one worker at a time. Each job claims the run
  under a fresh lease token, and every write is fenced on that token: a
  worker whose lease expired and was claimed by another has its next
  write refused, and its job ends without settling anything.

## Failure and compensation

`step()` retries a throwing closure up to `maxAttempts` attempts in all,
waiting the queue worker's retry delays between them ({doc}`queue`).
The last failure is recorded and thrown into `run()` as `StepFailed`,
carrying the step name and the original exception's class and message.
A `transaction()` closure that throws rolls back and fails at once,
with no retry. A replay throws the same `StepFailed` at the same call,
so a `catch` takes the same path every time.

A cancelled run compensates the same way. `WorkflowCancelled` is thrown
once, at the next context call; calls after it run normally:

```{code-block} php
use Kinetis\Workflow\Exception\WorkflowCancelled;

$charge = $wf->step('charge', fn () => $this->payments->charge($orderId, key: $wf->stepKey()));

try {
    $wf->awaitSignal('delivered', timeout: new DateInterval('P14D'));
} catch (WorkflowCancelled) {
    $wf->step('refund', fn () => $this->payments->refund($charge));

    return 'cancelled'; // the run completes; rethrowing settles it as failed
}
```

An exception that escapes `run()` settles the run as failed, recording
its class and message. A settled run never resumes, by itself or through
`workflow:recover`.

A failure of the engine's own writes, a database outage for example, is
not a workflow failure: the job throws and the run stays leased. Once
the lease expires, `workflow:recover` queues it again and it resumes
from its last record.

## Waits

`sleep(DateInterval|DateTimeImmutable)` and `awaitSignal()` park the
run: the worker records the wait, releases the lease and moves on to
other jobs. Nothing is held in the worker while a run waits.

A trial that waits a week, reminds the customer, sleeps until the
trial ends, then downgrades:

```{code-block} php
public function run(WorkflowContext $wf, string $accountId, DateTimeImmutable $trialEnds): void
{
    $wf->sleep(new DateInterval('P7D'));
    $wf->step('remind', fn () => $this->mailer->sendTrialReminder($accountId));

    $wf->sleep($trialEnds);
    $wf->step('downgrade', fn () => $this->accounts->downgrade($accountId));
}
```

A wait of at most 900 seconds is woken by a delayed continuation job;
SQS caps a delay there ({doc}`queue`). A longer sleep or signal timeout,
and an `awaitSignal()` without a timeout, push no job: a signal or
`cancel()` wakes the run, and `workflow:recover` wakes it once its time
has come ({ref}`workflows-schedule`). A run resumes no earlier than the
second its wait ends, and as late as the queue and the recovery
interval make it.

## The lease

A worker holds a run under a lease of `WORKFLOW_LEASE_SECONDS`, 300 by
default, renewed at every recorded call and at nothing in between. Keep
the lease above the longest step: a step that runs longer than the
lease lets `workflow:recover` hand the run to another worker while the
first is still in the step, which then runs the step a second time and
has its own record refused. A shorter lease recovers a dead worker's
runs sooner.

A lease written with one worker's clock is judged with another's, so
keep the workers' clocks synchronized, as for {doc}`queue-sql`'s
visibility timeout.

## Limits

| Limit | Value |
| --- | --- |
| A workflow name | 1 to 128 letters, digits, `.`, `_`, `:` and `-`, starting with a letter. |
| A run id | 1 to 128 letters, digits, `.`, `_`, `:` and `-`, starting with a letter or a digit. |
| A step or signal name | 1 to 191 characters of UTF-8. |
| A recorded value, the arguments or a payload | 16 MiB of JSON on MySQL, whose `max_allowed_packet` must exceed it; 1 GB on Postgres. |
| A recorded failure message | 2048 bytes: invalid UTF-8 is substituted, then a longer message is cut on a character boundary. A `StepFailed` carries the message as recorded. |

The runs and steps tables hold the arguments, results and payloads you
pass: treat them with the sensitivity of that data. `workflow:prune`
removes them.

## See also

- {doc}`appendix-packages` for every class and method.
- {doc}`queue` for workers, retries and delayed jobs.
- {doc}`scheduler` for running `workflow:recover` and `workflow:prune`.
