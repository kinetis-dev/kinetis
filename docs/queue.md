# Queue

````{note}
Not part of core. Install it separately, with one backend package:

```{code-block} sh
composer require kinetis/queue kinetis/queue-redis
```
````

Push a job from application code, and a separate `kinetis queue:work`
process runs it later, possibly on another machine. `kinetis/queue`
holds the `Kinetis\Queue\QueueInterface` contract, the worker and the
CLI commands; each backend is its own package. {doc}`appendix-queue` has
the precise delivery, worker and backend contracts behind this guide.

## Choose a backend

| `QUEUE_CONNECTION` | Package | Choose it when | Setup |
|---|---|---|---|
| `redis` | `kinetis/queue-redis` | You run a standalone Redis server and want low-latency jobs | {doc}`queue-redis` |
| `sql` | `kinetis/queue-sql` | Jobs should live in the MySQL or Postgres database you already back up | {doc}`queue-sql` |
| `sqs` | `kinetis/queue-sqs` | You run on AWS, or another AWS account or service consumes the jobs | {doc}`queue-sqs` |
| `rabbitmq` | `kinetis/queue-rabbitmq` | You already route work through a RabbitMQ broker | {doc}`queue-rabbitmq` |

The Redis backend connects to one Redis node, not to a Redis Cluster
(see {doc}`queue-redis`).

```{code-block} text
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
```

`QUEUE_CONNECTION` has no default. Setting it is all the container
wiring there is: this package's bootstrap binds `QueueInterface` to the
selected backend, built on first use, so a controller or job
constructor-injects it with no `bootstrap.php` code. A `QueueInterface`
binding in your own `bootstrap.php` wins. Selecting a backend whose
package is not installed raises
`Kinetis\Queue\Exception\QueueUnavailableException`, naming the
selector and the package.

The backend built that way owns the connection its factory opened, and
this package closes it once the worker ends. A backend you build
yourself carries the same `dispose()` and its registration is yours
(see {doc}`appendix-queue`'s "Connection ownership").

### Named connections

`QUEUE_CONNECTION` selects the `default` connection's backend. Any other
connection has its own selector, and the backend reads its keys under
the same name:

```{code-block} text
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
QUEUE_LEDGER_CONNECTION=sql
DB_LEDGER_CONNECTION=pgsql
DB_LEDGER_HOST=ledger.internal
```

`QUEUE_CONNECTION_NAME` picks the connection the bootstrap binds,
`default` when unset. `QUEUE_CONNECTION_NAME=ledger` binds the SQL
connection above and needs `QUEUE_LEDGER_CONNECTION`; `QUEUE_CONNECTION`
alone does not select it. Code that builds a connection by name calls
`Kinetis\Queue\QueueFactory::fromConfig($config, 'ledger')`, and a
worker runs one with `--connection` (see [Run a worker](#run-a-worker)).
{doc}`appendix-queue`'s "Named connections" is the contract, and its
"Multiple backends" wires several connections into one application;
{doc}`config` lists every queue key.

## Write a job

A job is a plain class implementing `Kinetis\Queue\Job`:

```{code-block} php
use Kinetis\Queue\Job;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final readonly class SendWelcomeEmail implements Job
{
    public function __construct(
        public string $email,
        public string $name,
    ) {}

    public function handle(MailerInterface $mailer): void
    {
        $mailer->send(
            new Email()
                ->from('noreply@example.com')
                ->to($this->email)
                ->subject('Welcome')
                ->text("Welcome, {$this->name}!"),
        );
    }
}
```

`MailerInterface` is bound by `kinetis/mailer` (`composer require
kinetis/mailer`) once `MAILER_DSN` is set (see {doc}`mailer`).
`handle()`'s parameters are resolved from the container when the job
runs, the way a controller method's are, and each must be class-typed.
The constructor holds only the data the job needs, because the job is
stored and rebuilt in a worker process.

### What a constructor argument can hold

Every constructor parameter needs a same-named property, and every value
must survive a JSON round trip:

- `null`, `bool`, `int`, a finite `float`, or a valid UTF-8 `string`;
- a list, or a map with string keys, of those values, nested up to 32
  levels;
- as a top-level argument only, a `BackedEnum` case or a
  `DateTimeImmutable`, when the parameter's type names exactly that enum
  class or `DateTimeImmutable`.

Pass identifiers rather than entities, services or open resources, and
load what the job needs inside `handle()`. Anything else raises
`Kinetis\Queue\Exception\UnserializableJobException` at `push()`,
naming the argument but never its value, rather than failing later in a
worker. The [argument contract](appendix-queue.md#job-arguments) has the
exact rules.

### Keeping sensitive arguments out of the log

When a job is given up on, the worker logs its arguments. Mark any
parameter holding a token, an address or customer data
`Kinetis\Queue\Attributes\Sensitive`, and it is logged as `[redacted]`
in the log line, in `JobFailedPermanently`, and in what
`queue:failed` prints:

```{code-block} php
use Kinetis\Queue\Attributes\Sensitive;
use Kinetis\Queue\Job;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final readonly class SendPasswordReset implements Job
{
    public function __construct(
        public int $userId,
        #[Sensitive]
        public string $email,
        #[Sensitive]
        public string $resetToken,
    ) {}

    public function handle(MailerInterface $mailer): void
    {
        $mailer->send(
            new Email()
                ->from('noreply@example.com')
                ->to($this->email)
                ->subject('Reset your password')
                ->text("Reset your password: https://example.com/reset?token={$this->resetToken}"),
        );
    }
}
```

The handler uses the same `MailerInterface` as above and puts the token
only into the email it sends, never into a log line or exception message
of its own.

```{code-block} json
"args": {"userId": 4812, "email": "[redacted]", "resetToken": "[redacted]"}
```

Leaving `userId` unmarked keeps the record actionable: you can find the
account and issue a new reset. A marked array or object is redacted
whole.

`#[Sensitive]` governs logging, not storage. The backend stores every
argument in full, because the worker needs it, and so does
{doc}`queue-failed-jobs`, because a retry needs it, so protect both like
the database. When a secret must not reach queue storage at all,
pass an identifier and load the secret inside `handle()`.

## Push a job

```{code-block} php
use Kinetis\Queue\QueueInterface;

final readonly class RegistrationController
{
    public function __construct(private QueueInterface $queue) {}

    #[Post('/register')]
    public function store(#[Body] RegisterRequest $data): array
    {
        // ...
        $this->queue->push(new SendWelcomeEmail($data->email, $data->name));

        return ['status' => 'registered'];
    }
}
```

`push()` targets the `default` queue with no delay unless told
otherwise, and accepts a per-job attempt cap:

```{code-block} php
$this->queue->push(new SendReminderEmail($userId), delaySeconds: 3600);
$this->queue->push(new GenerateReport($reportId), queue: 'reports');
$this->queue->push(new SendWelcomeEmail($data->email, $data->name), maxAttempts: 3);
```

`push()` returns once the backend has stored the job. It suspends the
calling Fiber instead of blocking the worker while it waits, so it can
run beside other I/O through {doc}`concurrency`'s `concurrently()`.

### When `push()` throws

- `InvalidQueueArgumentException`, `UnserializableJobException`, or a
  backend's delay-limit `InvalidArgumentException` is raised before the
  backend is contacted. Nothing was queued; fix the call.
- Any other exception (a lost connection, an expired timeout, an
  unconfirmed RabbitMQ publish) can follow a write the backend already
  applied. Treat the job as possibly queued. Do not report that it was
  not sent, and push it again only when its handler tolerates running
  twice ([A job can run more than once](#a-job-can-run-more-than-once)).

[What `push()` guarantees](appendix-queue.md#what-push-guarantees)
defines each backend's confirmed write.

## Run a worker

```{code-block} sh
vendor/bin/kinetis queue:work
```

The worker pops one job, runs `handle()` in a fresh request scope,
settles the job with the backend, disposes the scope, and pops the next.
Services a job resolves through its scope are discarded with it; only
services registered on the application scope persist between jobs. A job
whose `handle()` takes a `TransactionGuard` (see {doc}`persistence`) and
leaves a transaction open has it rolled back when its scope is disposed,
before the next job runs.

Without options, the worker runs the queue `QueueInterface` resolves to:
the bootstrap's connection or your own binding. `--connection=<name>`
runs that named connection instead, built from its own selector;
`--connection=default` runs the connection `QUEUE_CONNECTION` selects
even when your `bootstrap.php` binds another queue:

```{code-block} sh
vendor/bin/kinetis queue:work --connection=ledger
```

Run as many `queue:work` processes as you need, on as many machines,
against the same backend. They coordinate nothing beyond the queue names
they watch. `QUEUE_POLL_TIMEOUT` (default `5`, a positive number of
seconds) is how long an idle worker waits for a job before it checks for
a stop signal again. To keep one job per key, or to cap how many jobs of
one type run at once, see {ref}`recipes-coordination`.

## Retries and failures

A job whose `handle()` throws is logged, and the worker moves on to the
next job. `maxAttempts` is the total number of attempts: once a job's
attempt count reaches it, that failure is final and the job is removed.
A job pushed without `maxAttempts` uses the worker's `QUEUE_MAX_ATTEMPTS`,
which defaults to `0`: **with no cap set anywhere, a job that fails once
is given up on.**

```{code-block} text
QUEUE_MAX_ATTEMPTS=5
```

A retry is delayed, not immediate. The worker asks the backend to hold
the job for `min(900, QUEUE_RETRY_BASE_DELAY_SECONDS * 2 ** (attempt -
1))` seconds, doubling per failed attempt up to fifteen minutes, so a
job failing against a dependency that is down does not spend every
attempt in milliseconds before that dependency comes back. With the
default base of `5` and four attempts, the retries fall at 5, 10 and 20
seconds and the fourth failure is final.

```{code-block} text
QUEUE_RETRY_BASE_DELAY_SECONDS=5
```

The base accepts `0` through `900`; `0` selects immediate retries. The
15-minute ceiling is worker policy and is not configurable.

The worker never sleeps and holds nothing while a job waits: each
backend holds a delayed retry with the same durable mechanism a delayed
`push()` uses (a later `available_at` on SQL, a due score in Redis's
delayed set, an SQS visibility timeout, a RabbitMQ delay-ladder
publication) and the worker goes straight back to polling. Like a
delayed `push()`, the delay is a floor rather than a wall-clock
schedule.

No setting retries a job forever. `maxAttempts` is checked only after
`handle()` throws, so it cannot stop a job whose process dies each time
it runs.

A failure with attempts remaining is logged without the job's arguments
and released, since the backend still holds its payload. A final failure
is logged with them:

```{code-block} json
{
    "level": "error",
    "message": "Job \"App\\SendWelcomeEmail\" failed permanently after 3 attempt(s): Connection refused",
    "context": {
        "job": {
            "class": "App\\SendWelcomeEmail",
            "queue": "default",
            "attempts": 3,
            "args": {"email": "a@b.com", "name": "Ana"}
        },
        "exception": "..."
    }
}
```

Install {doc}`queue-failed-jobs` to keep every job given up on in a
table, with commands to list, retry, forget and prune the records; the
worker records the job before the backend deletes it. Without it, that
log entry is the only record, and the default logger writes it to
stderr or PHP's error log unless the application binds a durable logger
({doc}`logging`). `QueueWorker` dispatches
`Kinetis\Queue\Events\JobFailedPermanently` once the backend has deleted
the job, with the same redacted data and the failed-job record's id, so
a listener can alert someone. `JobSucceeded` and `JobReleased` report
the other outcomes (see {doc}`events`). All four worker events carry
`durationMs`, the job handler's wall-clock time in this worker in
milliseconds, excluding pop and settlement. A throwing listener, telemetry backend or logger never
changes a job's outcome
([observers](appendix-queue.md#observers-never-decide-or-rewrite-the-outcome)).

A stored message that cannot be decoded (hand-edited, or written by
another producer) is deleted and logged as a warning instead of being
retried ([malformed messages](appendix-queue.md#malformed-stored-messages)).

### Choose the retry delay in the handler

A handler that knows when a retry can succeed throws
`Kinetis\Queue\Exception\RetryLater` with the delay in seconds, and the
worker releases the job for exactly that long instead of the computed
backoff. Type-hint `Kinetis\Queue\JobAttempt` in `handle()` to learn
which attempt is running (`$number`, 1-indexed) and whether a throw from
it is final (`$last`):

```{code-block} php
use Kinetis\Queue\Exception\RetryLater;
use Kinetis\Queue\Job;
use Kinetis\Queue\JobAttempt;

final readonly class SyncInventory implements Job
{
    private const array SCHEDULE = [60, 600, 3600];

    public function __construct(public int $warehouseId) {}

    public function handle(InventoryClient $client, JobAttempt $attempt): void
    {
        if (!$client->sync($this->warehouseId)) {
            $delay = self::SCHEDULE[min($attempt->number, \count(self::SCHEDULE)) - 1];

            throw new RetryLater($delay, "Warehouse {$this->warehouseId} is unavailable.");
        }
    }
}
```

`RetryLater` is a failure like any other: it spends an attempt, and on
the final attempt the job is failed and the delay is unused. The message
is what the worker's failure line reports. The delay is not capped at
900 seconds; `RetryLater` refuses one below `0` or above
`RetryLater::MAX_SECONDS` (36,000 seconds, ten hours) when it is
constructed. `SyncQueue` reports its one inline attempt as the last.

Each backend holds a released job its own way, and the ceiling is the
narrowest of them:

| Backend | How a release waits | Longest release delay |
| --- | --- | --- |
| SQL | `available_at` moves to now plus the delay | No limit of its own |
| Redis | A due score in the `:delayed` sorted set | No limit of its own |
| RabbitMQ | A delay-ladder publication | 4,194,303 seconds; longer is refused before publishing |
| SQS | `ChangeMessageVisibility` on the received message | 43,200 seconds, and never past twelve hours from when the message was received |

SQS refuses a visibility timeout beyond what is left of the received
message's twelve hours, and a refused `release()` stops the worker with
nothing settled. Ten hours leaves the handler's own run time room under
that limit.

### Delayed jobs

`delaySeconds` is a floor: the job cannot be popped before the delay
elapses, and can run later. Redis and SQL make a due job available on
the next `pop()` a worker makes, so a delayed job runs late while every
worker is busy. SQS caps a delay at 900 seconds and RabbitMQ at
4,194,303 seconds (about 48 days); `push()` rejects a longer delay
before anything is sent.

## Prioritize with named queues

A worker watches one or more queue names, in priority order:

```{code-block} sh
vendor/bin/kinetis queue:work --queue=high,default
```

Priority is list order, not a per-job score: this worker takes every job
on `high` before it takes one from `default`. A queue name absent from
`--queue` is invisible to that worker: jobs pushed to `reports` wait
until some worker watches `reports`. Omitting `--queue` watches
`default` only.

A job pushed to `high` while the worker is running a `default` job waits
for that job to finish. A queue name is letters, digits, hyphens and
underscores, up to 80 characters, and is rejected before any backend
I/O otherwise. The [`pop()` contract](appendix-queue.md#the-pop-prioritytimeout-contract)
defines sweep order and timeouts on each backend.

## Deploys and restarts

`SIGTERM` and `SIGINT` stop the worker after the job in flight: it
settles that job, exits `0`, and leaves nothing reserved. Those two are
the only signals it handles: any other one ends the process where it
stands, mid-job included. Decide four things:

- **The signal the supervisor actually sends.** Docker, systemd and
  Kubernetes all send `SIGTERM` by default, but a Docker image can
  declare its own `STOPSIGNAL` and the official PHP FPM images declare
  `SIGQUIT`. A worker image built `FROM php:8.5.14-fpm` inherits that, and
  `docker compose stop` then kills the worker mid-job while every
  default in the stack still says `SIGTERM`. Put it back explicitly
  (`STOPSIGNAL SIGTERM` in the image, or `stop_signal: SIGTERM` on the
  Compose service) and read back what the running container will get
  rather than assuming the default survived the base image:

  ```{code-block} sh
  docker inspect --format '{{.Config.StopSignal}}' "$(docker compose ps -q queue-worker)"
  ```

  The same command takes an image name instead, to check a base image
  before anything runs.
- **The grace period.** A worker signalled while it waits for a job can
  still receive one and run it before stopping, so set the supervisor's
  grace period above your slowest job plus `QUEUE_POLL_TIMEOUT`. Docker's default is
  10 seconds (`--stop-timeout`, or `stop_grace_period` in Compose), and
  Kubernetes' `terminationGracePeriodSeconds` defaults to 30. A worker
  killed mid-job leaves its job reserved until the backend redelivers it
  (see [Visibility timeout](#visibility-timeout)), and the job runs
  again.
- **`ext-pcntl`.** Graceful shutdown needs it, and the official PHP
  Docker images do not load it: add `docker-php-ext-install pcntl` to
  your image. Without it `queue:work` prints a warning at startup, and a
  deploy interrupts whatever job is running.
- **Job changes across the deploy.** While old and new workers run side
  by side, jobs cross in both directions: new workers receive jobs the
  old code pushed, and old workers receive jobs the new code pushed. A
  job whose constructor arguments the receiving code does not accept
  fails with `Kinetis\Queue\Exception\JobReconstructionException`, which
  counts as a failed attempt. Keep a job's constructor shape identical
  across the rollout, or drain its queue before publishing the changed
  shape. Keep a removed job class until the jobs pushed with it have
  drained.

## A job can run more than once

Delivery is at least once: while workers are running and the backend
holds a job, the job is delivered until a worker settles it, and it can
be delivered more than once. That is not a promise the job eventually
runs: nothing is delivered while the backend is unavailable, and a job
the backend deletes, such as an SQS message outliving its retention
period, is gone.

Redis, SQL and RabbitMQ reserve a job atomically, so two workers never
receive the same delivery at the same instant. SQS hides a received
message on a best-effort basis and can hand it to a second worker while
the first is still running it. On every backend the same job also runs
again when:

- a worker dies after the job's work and before the backend records the
  result;
- a job outlives its visibility timeout (because its worker died, or
  because it never yielded long enough to be renewed) and a second
  worker starts it;
- a RabbitMQ retry stops between publishing the replacement and
  discarding the original;
- you push again after a `push()` whose outcome was unknown;
- with {doc}`queue-failed-jobs` installed, a job given up on is recorded
  and then not deleted (the worker dies in between, or the delete fails
  or is lost), so it runs again and can leave more than one record, even
  for a job that later succeeds; an interrupted `queue:retry` pushes the
  job again on the next retry ([duplicate records](queue-failed-jobs.md#duplicate-records)).

Write every handler so that running it twice, or twice at once, has no
duplicate effect:

- Pass an identifier for the work (an order ID, or a key generated when
  you push) and record it in the same atomic operation as the job's effect.
  In a database, use a unique constraint in the same transaction. When one
  Redis node owns both values, use one Lua script that writes the marker and
  effect together; {doc}`appendix-redis` shows the `script()` transport call.
  A later or concurrent run then observes the marker and skips the effect.
  This makes the handler's effect idempotent; it does not make queue
  acceptance and that later effect one transaction.
- Prefer writes that converge, such as setting a status or upserting a
  row, over writes that accumulate, such as incrementing a counter or
  appending a row.
- Send that same key to an external API that accepts an idempotency key,
  such as a payment provider.

### Visibility timeout

Each backend holds a popped job for a bounded time and hands it to
another worker if the first never settles it:

| Backend | A worker that dies mid-job | Controlled by |
|---|---|---|
| `kinetis/queue-redis` | Redelivered once its lease passes the timeout, by any worker's next `pop()` | `QUEUE_VISIBILITY_TIMEOUT_SECONDS`, default `300` |
| `kinetis/queue-sql` | Reclaimed once its reservation passes the timeout | `QUEUE_VISIBILITY_TIMEOUT_SECONDS`, default `300` |
| `kinetis/queue-sqs` | Redelivered when the message's visibility timeout expires | `QUEUE_VISIBILITY_TIMEOUT_SECONDS`, default `300`, sent on every receive and overriding the queue's own attribute |
| `kinetis/queue-rabbitmq` | Redelivered as soon as the worker's connection drops | Nothing to configure |

The timeout sizes how long a *crashed* worker's job waits to come back,
not how long a job may take: the worker extends it while the job runs.
Too long, and a crashed worker's job waits that long.

### Reservation renewal

On Redis, SQL and SQS the worker renews the reservation of the job it is
running, at half the visibility timeout, for as long as the handler
runs. A job that legitimately takes longer than the window keeps its
delivery instead of being handed to a second worker. Nothing is
configured and nothing is exposed to a job: renewal is the worker's, and
a job never sees its own receipt.

`kinetis/queue-rabbitmq` needs none (the channel holds the
unacknowledged delivery for as long as the connection lives), and
`SyncQueue` has no reservation.

Delivery is still at least once. Renewal stops when:

- **the worker dies.** That is the point: nothing renews, the window
  expires, and the job comes back.
- **the handler never yields.** A CPU-bound loop that never suspends
  gives the event loop no chance to run the renewal, so the window
  expires under it. Break long computation with I/O, or set the timeout
  above it.
- **SQS reaches a message's 12-hour maximum**, which AWS counts from the
  receive rather than from the last renewal.

A renewal the backend refuses does not fail the job, settle it, or stop
the worker. The worker keeps trying for the rest of the job (a refused
call says nothing about whether the next one will be refused) and, once
it has attempted the job's own settlement, logs one `error` naming how
many renewals failed and the last exception. Read it as "this job may
have been handed to another worker as well": the same thing an
idempotent handler already tolerates.

A renewal the worker cannot *wait out* before settling is the one that
stops it, and the delivery is left unsettled. A renewal still able to
resume could overwrite the backoff a delayed `release()` had just
written, so nothing is acked, released or failed; the visibility timeout
brings the job back instead.

[Reservation renewal](appendix-queue.md#reservation-renewal) carries the
per-backend operations, the fences and the worker's watcher rules.

### When a settlement is lost

Redis and SQL tell a worker when the delivery it is settling is already
over: its timeout passed and another worker took the job. The worker
writes nothing, dispatches `Kinetis\Queue\Events\JobSettlementLost`
instead of the success or failure event, logs a warning, and continues.
Read it as "another worker may be running, or may already have run, this
job". An idempotent handler needs nothing more; frequent occurrences mean
renewal is not keeping up: a handler that never yields, or workers
being killed. SQS and RabbitMQ settle without that check, so a lost
delivery there is not reported as one.

Any other exception from settling a job (a dropped connection, a
backend refusing writes) stops the worker, and its supervisor should
restart it. Whether that settlement was applied is unknown, so the job
may run again. The [failure vocabulary](appendix-queue.md#failure-vocabulary)
lists each exception and event and what it proves.

## Inspect and clear a queue

`queue:stats` reports how many jobs are waiting:

```{code-block} sh
vendor/bin/kinetis queue:stats --queue=high,default
```

```{code-block} text
QUEUE    WAITING
high     12
default  3
----------------
total    15
```

The count includes jobs still inside their delay and excludes jobs a
worker holds. SQS reports estimates, and RabbitMQ reads its queues one at
a time rather than at one instant; both answer whether a queue is
draining or backing up.

### Clearing is a separate capability

Clearing lives on `Kinetis\Queue\ClearableQueueInterface`, which extends
`QueueInterface` and which a backend declares only when it can discard
exactly the jobs waiting on a queue:

| Backend | Clearing |
|---|---|
| `kinetis/queue-redis` | Yes |
| `kinetis/queue-sql` | Yes |
| `kinetis/queue-rabbitmq` | Yes |
| `Kinetis\Queue\SyncQueue` | Yes: always `0`, since nothing is stored |
| `kinetis/queue-sqs` | No (see {doc}`queue-sqs` for emptying an SQS queue) |

`queue:clear` discards waiting jobs, delayed ones included, and requires
`--force` because there is no copy to restore from:

```{code-block} sh
vendor/bin/kinetis queue:clear --queue=default --force
```

A job a worker holds is never removed. Against a backend without the
capability the command names that backend and exits 1, and a malformed or
repeated name anywhere in `--queue` leaves every listed queue untouched.
To clear a queue from application code, see
[Clearing from application code](appendix-queue.md#clearing-from-application-code).

## Run jobs inline in development: `SyncQueue`

```{code-block} php
:caption: bootstrap.php

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\SyncQueue;
use Kinetis\Runtime\AppEnvironment;

return static function (AppScope $app, Config $config): void {
    if (AppEnvironment::detect($config->get('APP_ENV')) === AppEnvironment::Development) {
        $app->instance(QueueInterface::class, new SyncQueue($app));
    }
};
```

`SyncQueue::push()` runs the job immediately, so no worker process is
needed while developing. It behaves like a real worker where it matters:

- The job goes through the same serialization round trip, and the
  rebuilt instance runs, so an argument that cannot be queued fails here
  at `push()`.
- Each `push()` gets its own fresh request scope, so a job that reaches
  request-scoped state by accident fails in development too.
- Arguments are validated as a durable backend validates them.

Unlike a worker, it lets a failing job's exception propagate to the
caller of `push()`, so you see the real error. It ignores `queue`,
`delaySeconds` and `maxAttempts`, and it is registered in bootstrap code
rather than selected through a queue connection, since no worker has
anything to pop from it.

## See also

- {doc}`appendix-queue`: delivery, worker and backend contracts.
- {doc}`queue-redis`, {doc}`queue-sql`, {doc}`queue-sqs` and
  {doc}`queue-rabbitmq`: backend setup.
- {doc}`queue-failed-jobs`: keeping, listing and retrying jobs given up
  on.
- {doc}`scheduler`: pushing jobs and commands on a recurring schedule.
- {doc}`persistence`: connecting to MySQL and Postgres.
- {doc}`redis`: the Redis transport under `kinetis/queue-redis`.
- {doc}`migrations`: running the SQL backend's migration.
- {doc}`events`: lifecycle events, and listeners marked `ShouldQueue`.
  [Queued event listeners](appendix-queue.md#queued-event-listeners)
  covers how those run on a worker, and
  [Multiple backends](appendix-queue.md#multiple-backends) covers running
  different queues on different backends.
- {doc}`telemetry`: traces that follow a job from push to worker.
