---
orphan: true
myst:
  html_meta:
    robots: noindex
---

# Application Recipes

Routing guidance for an AI coding agent: compact routes for tasks that
recur across Kinetis applications. Each recipe names the pages that hold
the actual contract and routes to them rather than restating it: read
those before writing code. Start at {doc}`agent-workflow` if a task does
not match one of these. A human developer wants the linked guides
directly: {doc}`routing-validation`, {doc}`session`,
{doc}`query-builder`, and the rest each recipe below routes through.

## JSON HTTP endpoint with request DTO validation

- **Guides**: {doc}`routing-validation`, {doc}`appendix-routing-validation`.
- **Lifecycle/I-O**: the request DTO and its controller resolve fresh
  from the request scope on every request; nothing about one request's
  input persists past it.
- **Security/integrity**: the body is decoded and validated before the
  controller runs, so neither a malformed nor an invalid request reaches
  application code; put every constraint on the DTO, not in checks
  scattered through the controller.
- **Statuses**: the framework fixes these, and no controller or
  renderer chooses them. A body that is not valid JSON, or not a JSON
  object, is a `400` with `{"error": "<message>"}`; it is never
  validated, so it is not a `422`. A nonblank body under an unsupported
  `Content-Type` is a `415`, and one over `MAX_BODY_SIZE` is a `413`.
  Only a decoded object that fails the DTO's constraints is the `422`
  problem document. See {doc}`routing-validation`'s "The request body".
- **Verification**: a {doc}`testing` `TestClient` request for a valid
  payload and for each violation, asserting the `422` and its violation
  list, and one with a malformed JSON body asserting the `400`.
- **Non-goal**: hand-written validation duplicating what a constraint
  attribute already expresses, and middleware that rewrites the
  framework's `400` into a `422`.

## Constrained or catch-all route

- **Guides**: {doc}`routing-validation`'s "Route constraints", then the
  complete rules in {doc}`appendix-routing-validation`'s "Route
  constraints".
- **Lifecycle/I-O**: a route's `where` map is fixed at registration and
  compiled once, like the rest of the route; nothing about it varies per
  request.
- **Security/integrity**: a `where` fragment decides whether the route
  admits a path (a mismatch is a `404` and no controller runs), while
  the parameter's type and validation attributes still decide the value,
  whose failure is a `422`. Registration rejects a fragment that is not
  self-contained or uses `(*ACCEPT)`, so a fragment cannot detach the
  rest of the route. A constraint never picks between two routes:
  same method and path shape is a duplicate whatever the fragments say.
  A catch-all such as `.*` captures raw text that may hold `//` or `..`;
  validate and canonicalise it before any filesystem use.
- **Verification**: a `TestClient` request the constraint admits, one it
  rejects asserting the `404`, and, where the value is also validated,
  an admitted request asserting the `422`. The generated document
  carries the fragment as `x-kinetis-route-constraint` on the path
  parameter; assert it there rather than expecting a JSON Schema
  `pattern`.
- **Non-goal**: using constraints to route one path shape to different
  handlers, or relying on `/files/{path}` to answer `/files` itself.

## Browser form with session, CSRF, and validation errors

- **Guides**: {doc}`session`, {doc}`routing-validation`, {doc}`middleware`,
  {doc}`views`.
- **Lifecycle/I-O**: the session is request-scoped through
  `SessionMiddleware`; see {doc}`container` when a value needs to
  outlive one request some other way.
- **Security/integrity**: `CrossOriginProtectionMiddleware`, bound and
  registered globally in `bootstrap.php` per {doc}`middleware`'s
  "Cross-origin protection", refuses a cross-origin form submission
  before routing. `CsrfMiddleware` runs after `SessionMiddleware`
  in the pipeline; every state-changing form carries `csrfToken()`, and
  a missing or mismatched token is refused before the controller runs.
  A valid submission with an invalid field gets the default `422`
  `application/problem+json` response; an application that wants an
  HTML redirect or a re-rendered form instead must implement and bind
  its own `ValidationExceptionRendererInterface`, per {doc}`middleware`'s
  "Rendering validation failures".
- **Verification**: a `TestClient` submission with
  `Sec-Fetch-Site: cross-site` asserting the `403`, one with a missing
  or wrong token asserting the refusal, one with a valid token and an invalid
  field asserting the default `422` problem document, and (only when
  the application installs a custom renderer) a test of that renderer's
  own response instead of assuming automatic form rendering.
- **Non-goal**: a CSRF token as the only protection on a state change
  that also needs its own authorization check.

## Database-backed bounded list with pagination

- **Guides**: {doc}`query-builder`, {doc}`persistence`.
- **Lifecycle/I-O**: the link resolves from the shared connection
  `kinetis/database-bridge` registers on `AppScope` (under a
  persistent worker, its connection pool), not a request-scoped object;
  a query still suspends the calling Fiber rather than blocking the
  worker.
- **Security/integrity**: page size and any filter come through the
  same validated DTO as the rest of the request, and every value binds
  as a parameter rather than being interpolated into SQL.
- **Verification**: an integration test against a real database
  asserting the page boundary (the right rows, in order, with a stable
  cursor across an intervening write).
- **Non-goal**: an unbounded `SELECT`, or an `OFFSET` walk over a table
  the application does not control the size of.

## Transactional mutation with explicit failure behavior

- **Guides**: {doc}`persistence` ("Transactions", "When a write's
  outcome is unknown", "Unique violations").
- **Lifecycle/I-O**: one `TransactionGuard` per unit of work; every
  statement runs on the transaction it hands the callback, never the
  outer link.
- **Security/integrity**: a unique key settles a race instead of a
  read-then-write check, and a `COMMIT` that throws leaves the outcome
  unknown, never retried as though it were a rollback.
- **Verification**: a test that fails a statement mid-transaction and
  asserts nothing committed, plus one that exercises the
  unique-violation path.
- **Non-goal**: several related writes left as separate, individually
  committed statements outside one `transaction()` call.

## Application with a second database

- **Guides**: {doc}`persistence` ("Options and more connections");
  {doc}`appendix-database` ("Registering connections in
  `bootstrap.php`"); {doc}`orm` ("Entities on other connections");
  {doc}`query-builder` for a named link queried without the ORM.
- **Lifecycle/I-O**: the bridge builds, injects and closes the default
  connection. With the ORM, it also wires every connection an entity
  names with `#[Entity(connection: ...)]` and opens and closes one
  request-scoped manager per connection through `EntityManagerRegistry`;
  {doc}`orm`'s "Entities on other connections" states who closes each
  link. A named link queried without the ORM is explicit application
  wiring, down to who closes it.
- **Security/integrity**: a named connection reads every key under its
  own name (for `reporting`, `DB_REPORTING_DRIVER` rather than
  `DB_DRIVER`), so nothing it needs comes from the default connection's
  settings. Only the default is injected by type: code on the named
  connection asks `EntityManagerRegistry` for its manager, or is passed
  the named link explicitly. No relationship, flush or transaction spans
  the two databases.
- **Verification**: an integration test against each real backend,
  including one in which a unit of work on the named connection throws
  and the next asserts that nothing from it committed or stayed open.
- **Non-goal**: one transaction across both databases. Each connection
  commits on its own.

## Application with more than one search engine or connection

- **Guides**: {doc}`search-engines` ("More than one engine or
  connection"); {doc}`appendix-search` ("Named connections", "Why the
  client is short-lived", and "OpenSearch client internals");
  {doc}`bootstrapping`; {doc}`container`.
- **Lifecycle/I-O**: construct each named connection with its engine factory
  and bind it under an application-owned identity in `AppScope`. Follow the
  engine-specific client lifetime in {doc}`appendix-search`: the two engines
  do not have the same sharing contract. Dropping those application bindings
  when `AppScope` is disposed releases the transports they own.
- **Security/integrity**: inject the exact application identity into each
  repository. Keep its connection name, endpoint, credentials, timeout and
  index together; an index name is not a connection identity. When both
  engine packages are installed, do not let their competing `SearchClient`
  bindings or package-bootstrap order select a repository's engine.
- **Verification**: run the package bootstraps in both orders and assert that
  only the unused default `SearchClient` changes. Against the two real
  engines, write distinct markers through each repository and assert each
  marker and index is absent from the other engine. Rejecting an invalid
  timeout under each named prefix proves the two configuration scopes do not
  collapse.
- **Non-goal**: a connection registry, request-selected endpoint, cross-engine
  transaction, failover policy or translated query language.

## Queue job with retry/idempotency considerations

- **Guides**: {doc}`queue`, the installed backend's own page
  ({doc}`queue-redis`, {doc}`queue-sql`, {doc}`queue-sqs`,
  {doc}`queue-rabbitmq`), {doc}`appendix-queue`, and
  {doc}`appendix-redis` when Redis owns the effect.
- **Lifecycle/I-O**: a job's constructor arguments are its whole state;
  nothing request-scoped from the code that pushed it survives to the
  worker that runs it.
- **Security/integrity**: delivery is at least once, so a handler that
  is not safe to run twice records its idempotency key and effect in one
  atomic operation. In a database, use a unique key in the same transaction.
  When one Redis node owns both values, use one Lua script that writes the
  marker and effect together. On the pushing side, `QueueInterface::push()`
  is not enlisted in a transaction the caller has open: the job is enqueued
  even if that transaction rolls back. `kinetis/queue-sql`'s
  `SqlQueue::pushOn()` is the one backend API that places the row on a
  transaction the caller supplies, so the enqueue commits with the work
  (see {doc}`queue-sql`).
- **Verification**: run the handler twice with the same identifier and
  assert one effect, and exercise the permanent-failure path at
  `maxAttempts`. If the work must eventually complete, verify the recovery,
  dead-letter or reconciliation path as well; retry exhaustion alone loses
  the queue's ability to make further progress.
- **Non-goal**: treating delivery as exactly-once. Leaving `maxAttempts`
  unset defers to the worker's `QUEUE_MAX_ATTEMPTS`, which defaults to
  `0` and gives up after the first failed attempt: no setting retries a
  job forever. A released job is held by the backend for the
  exponentially-backed-off delay `QUEUE_RETRY_BASE_DELAY_SECONDS`
  produces, so a retry lands later rather than at once.

## Scheduled console command

- **Guides**: {doc}`scheduler`; {doc}`cli`, "Running commands on a
  schedule", for an external scheduler; and {doc}`persistence` for the
  unique key that claims a run. When each row stores its own due time,
  see {ref}`recipes-due-work`.
- **Lifecycle/I-O**: with {doc}`scheduler`, `#[Schedule]` names the
  command, `schedule:work` claims and enqueues each due slot, and a queue
  worker runs the command in the job's request scope. An external
  scheduler instead starts `vendor/bin/kinetis <command>` in its own
  process, which ends with the command, and sees its exit code.
- **Security/integrity**: the queue runs each enqueued slot at least once
  ({doc}`scheduler`'s "Delivery"), and an external scheduler can run a
  command twice or let two runs overlap, so the command is idempotent or
  claims its work under a unique key. With an external scheduler, a
  host-local lock does not cover several replicas; run the schedule in one
  place.
- **Verification**: run the command twice for the same slot and assert one
  effect, and assert a non-zero exit code on failure.
- **Non-goal**: running the command inside an HTTP worker, or catching up
  slots the scheduler missed.

## Outbound HTTP integration with deadline/cancellation/uncertain-write semantics

- **Guides**: {doc}`revolt-http-client`, {doc}`appendix-http-client`.
- **Lifecycle/I-O**: `withTimeout()` bounds the whole call, below
  whatever deadline is waiting on it, and `withMaxResponseBytes()`
  bounds the reply.
- **Security/integrity**: a `Transport` or `Timeout` failure on a
  non-idempotent write means the request may already have taken effect;
  look up the result, or use the API's own idempotency key, rather than
  resending it blind.
- **Verification**: a test against a mock HTTP client for the timeout
  and transport-failure branches, asserting the lookup path runs instead
  of a blind repeat.
- **Non-goal**: `withRetries()` on an endpoint whose `PUT`/`DELETE` is
  not actually idempotent.

## Broadcast update with truthful delivery semantics

- **Guides**: {doc}`broadcasting`.
- **Lifecycle/I-O**: triggering an event suspends the calling Fiber
  while the request to the broker is in flight; nothing about the
  broadcast is request-scoped state.
- **Security/integrity**: authorize every `private-`/`presence-` channel
  with `#[BroadcastChannel]`; an unauthorized subscription is refused
  before it reaches the broker.
- **Verification**: a test of the authorizer method's own logic (accept
  and reject cases) rather than a live broker.
- **Non-goal**: reading the trigger request's success as proof a
  subscribed client received the event. This package reports whether the
  broker accepted the event, not whether, or when, any client saw it.

## Application-owned MCP resource or tool

- **Guides**: {doc}`mcp`, {doc}`appendix-mcp`.
- **Lifecycle/I-O**: each message resolves and disposes its own request
  scope, the same way an HTTP request does, per {doc}`mcp`'s "Each
  message is its own request".
- **Security/integrity**: a tool's arguments validate exactly like a
  request DTO's fields, and nothing about the caller's identity persists
  past its own message.
- **Verification**: a unit test of the tool or resource method's own
  domain logic, plus a separate test that drives the registered
  definition through `McpServer::handle()` (see {doc}`appendix-mcp`'s
  "Malformed requests") to exercise `McpDispatcher` argument hydration,
  validation, and the MCP result envelope (a direct method call
  bypasses both).
- **Non-goal**: this documentation. `mcp-docs` serves only its own fixed
  page catalogue, whether reached directly or through Orbitron; an
  application's own tools and resources are `kinetis/mcp`'s job.

## Application on a non-default runtime adapter

- **Guides**: {doc}`runtime-adapters` ("Choose a runtime", "Choose an
  adapter explicitly"); {doc}`container`; {doc}`persistence` ("Driver
  selection"); {doc}`testing` ("Conformance-testing a runtime adapter");
  {doc}`appendix-testing` ("What each run proves").
- **Lifecycle/I-O**: `RequestScope` resolves fresh on every invocation
  under every adapter, persistent ones (the Kinetis HTTP server, the
  AMPHP runtime, FrankenPHP worker mode, RoadRunner, Lambda) included; request identity, request data and
  callbacks belong there and nowhere else. `AppScope` bindings, and any
  other state a process keeps outside `RequestScope` (a static, a
  global, a resident Fiber), can outlive one request on a persistent
  adapter and must never carry a request's identity, callbacks or data
  (see {doc}`container`'s `AppScope`/`RequestScope` split).
- **Security/integrity**: `DB_DRIVER=auto` selects the driver the chosen
  runtime supports (see {doc}`persistence`'s "Driver selection"). Do not
  infer or force a driver value observed under one runtime onto another;
  let the runtime choose it, or set it deliberately per that section's
  two documented exceptions.
- **Verification**: {ref}`testing-reference-conformance`'s "What each
  run proves" states each adapter's own proof limit; Lambda's shared
  conformance run is in-process and proves the event conversion alone,
  RoadRunner's runs against a real spawned `rr serve` process, and
  FrankenPHP's and PHP-FPM's run under their real SAPI in CI. When the
  open question is process lifecycle itself (whether `RequestScope`
  actually resets between invocations on the chosen adapter), drive one
  bounded real invocation or request sequence through that adapter's own
  runtime rather than the in-process driver call; the conformance suite
  alone does not establish that for every adapter.
- **Non-goal**: treating a local or single-process run as proof of a
  managed platform's own process lifecycle guarantees.

(recipes-clock)=

## A controllable clock

- **Guides**: {doc}`testing`, "Replacing what a test should not reach".
- **Shape**: the application binds a `Psr\Clock\ClockInterface` in
  `bootstrap.php` and injects it wherever it computes "what is due now".
  The application requires `psr/clock`; no Kinetis package does.

  ```{code-block} php
  use Psr\Clock\ClockInterface;

  final class NativeClock implements ClockInterface
  {
      public function now(): DateTimeImmutable
      {
          return new DateTimeImmutable();
      }
  }

  // bootstrap.php
  $app->instance(ClockInterface::class, new NativeClock());
  ```

  A test replaces the binding in `registerTestDoubles()` with a clock
  that returns a fixed `DateTimeImmutable`.
- **Boundary**: Kinetis binds no clock. It reads `time()` itself where
  processes must agree on wall-clock time: `kinetis/queue-sql` writes and
  compares `available_at` and `reserved_at` with it,
  `kinetis/queue-redis` scores a delayed job with it, and
  `kinetis/auth-jwt` takes `iat` and `exp` from it. An application clock
  moves none of those. Deadlines and timeouts are measured inside the
  packages that wait, and no application clock reaches them either.
- **Non-goal**: a framework clock abstraction, or freezing the queue and
  token timestamps from application code.

(recipes-coordination)=

## Coordinating work across processes

Each case below uses a store or process model the application already
runs. None holds a lock, transaction or connection while it waits.

(recipes-pacing)=

### Pacing a host

A `RequestPacer` given to `Http::withPacer()` spaces every attempt to one
origin across all worker processes; {ref}`http-client-pacing` states how
the client applies it. Each recipe below reserves a slot with one atomic
compare-and-advance on a shared row or key:

- `next_at = max(next_at, now) + interval`, returning the wait
  `max(0, old_next_at - now)`;
- when that wait exceeds `$maxWaitSeconds`, nothing is reserved and
  `reserve()` returns `null`.

`now` is the database or Redis server's clock, so processes on different
hosts agree on it. A limit of N requests per window is
`interval = window / N`. Build one pacer per paced origin and interval,
and register the client on `AppScope`:

```{code-block} php
:caption: bootstrap.php

use App\Http\PostgresPacer;
use App\Shipping\CarrierApi;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\RevoltHttpClient\Http;

return static function (AppScope $app, Config $config): void {
    $app->instance(CarrierApi::class, new CarrierApi(
        new Http()
            ->withBaseUrl('https://api.carrier.example/v2')
            ->withToken($config->required('CARRIER_API_TOKEN'))
            ->withRetries(3)
            // At most 30 requests a minute, across every process.
            ->withPacer(new PostgresPacer($app->get(PostgresLink::class), intervalSeconds: 2.0)),
    ));
};
```

The SQL pacers run on the injected link outside any transaction. Send a
paced request outside a transaction the caller holds on that link: a
PDO link, and a native link from the Fiber holding the transaction,
refuse client-level statements while it is open ({doc}`persistence`'s
"Transactions").

**PostgreSQL.** One statement inserts or advances the row. Its `WHERE`
leaves a slot that is too far away untouched, and then no row comes
back:

```{code-block} sql
CREATE TABLE request_pacing (
    origin  text PRIMARY KEY,
    next_at double precision NOT NULL -- Unix time of the next free slot
);
```

```{code-block} php
namespace App\Http;

use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\RevoltHttpClient\RequestPacer;

final readonly class PostgresPacer implements RequestPacer
{
    public function __construct(private PostgresLink $db, private float $intervalSeconds) {}

    public function reserve(string $origin, float $maxWaitSeconds): ?float
    {
        $row = $this->db->execute(
            <<<'SQL'
                INSERT INTO request_pacing AS p (origin, next_at)
                VALUES (?, extract(epoch FROM clock_timestamp()) + ?)
                ON CONFLICT (origin) DO UPDATE
                    SET next_at = greatest(p.next_at, extract(epoch FROM clock_timestamp())) + ?
                    WHERE p.next_at - extract(epoch FROM clock_timestamp()) <= ?
                RETURNING greatest(0, p.next_at - ? - extract(epoch FROM clock_timestamp())) AS wait
                SQL,
            [$origin, $this->intervalSeconds, $this->intervalSeconds, $maxWaitSeconds, $this->intervalSeconds],
        )->fetchRow();

        return $row === null ? null : (float) $row['wait'];
    }
}
```

**MySQL.** Without `RETURNING`, a short transaction locks the row,
computes the wait, advances the row and commits before `reserve()`
returns, so nothing stays locked while the client waits:

```{code-block} sql
CREATE TABLE request_pacing (
    origin  VARCHAR(255) PRIMARY KEY,
    next_at DOUBLE NOT NULL -- Unix time of the next free slot
);
```

```{code-block} php
namespace App\Http;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\RevoltHttpClient\RequestPacer;
use Throwable;

final readonly class MysqlPacer implements RequestPacer
{
    public function __construct(private MysqlLink $db, private float $intervalSeconds) {}

    public function reserve(string $origin, float $maxWaitSeconds): ?float
    {
        $tx = $this->db->beginTransaction();

        try {
            $tx->execute(
                'INSERT INTO request_pacing (origin, next_at) VALUES (?, 0) ON DUPLICATE KEY UPDATE next_at = next_at',
                [$origin],
            );
            $row = $tx->execute(
                "SELECT next_at, TIMESTAMPDIFF(MICROSECOND, '1970-01-01', UTC_TIMESTAMP(6)) / 1e6 AS now
                   FROM request_pacing WHERE origin = ? FOR UPDATE",
                [$origin],
            )->fetchRow();
            $nextAt = (float) $row['next_at'];
            $now = (float) $row['now'];
            $wait = max(0.0, $nextAt - $now);

            if ($wait > $maxWaitSeconds) {
                $tx->rollback();

                return null;
            }

            $tx->execute(
                'UPDATE request_pacing SET next_at = ? WHERE origin = ?',
                [max($nextAt, $now) + $this->intervalSeconds, $origin],
            );
            $tx->commit();

            return $wait;
        } catch (Throwable $e) {
            $tx->rollback();

            throw $e;
        }
    }
}
```

The clock is read after the row lock is held and in UTC, so neither
waiting for the lock nor the session time zone skews it.

**Redis.** One Lua script reads the server's `TIME`, so the decision and
the write are one atomic step. The key expires when its slot passes:

```{code-block} php
namespace App\Http;

use Kinetis\Redis\Client;
use Kinetis\RevoltHttpClient\RequestPacer;

final readonly class RedisPacer implements RequestPacer
{
    private const string RESERVE = <<<'LUA'
        local time = redis.call('TIME')
        local now = tonumber(time[1]) + tonumber(time[2]) / 1000000
        local slot = math.max(tonumber(redis.call('GET', KEYS[1]) or 0), now)
        if slot - now > tonumber(ARGV[2]) then
            return false
        end
        local nextAt = slot + tonumber(ARGV[1])
        redis.call('SET', KEYS[1], string.format('%.6f', nextAt), 'PX', math.ceil((nextAt - now) * 1000))
        return string.format('%.6f', slot - now)
        LUA;

    public function __construct(private Client $redis, private float $intervalSeconds) {}

    public function reserve(string $origin, float $maxWaitSeconds): ?float
    {
        $key = "request-pacing:{$origin}";
        $wait = $this->redis->script($key, self::RESERVE, [$key], [$this->intervalSeconds, $maxWaitSeconds]);

        return $wait === null ? null : (float) $wait;
    }
}
```

{ref}`redis-reference-client` registers the `Client`. Never run the
script again after `Kinetis\Redis\Exception\OutcomeUnknown`: it may
already have taken the slot. Let the exception propagate from
`reserve()`; the client passes it to the caller unchanged.

### Recording when a paced request was sent

A paced call can wait for its slot before anything reaches the wire, so
the time the call started is not the time the request was sent. To
record the first attempt's send time, wrap the shared pacer in a
per-call recorder. The client waits exactly the returned slot before it
issues the first attempt, and it refuses a slot that is not shorter than
the time left in the call's deadline:

```{code-block} php
namespace App\Http;

use Kinetis\RevoltHttpClient\RequestPacer;

final class FirstSendRecorder implements RequestPacer
{
    /** Unix time the first attempt was issued, or null before it is. */
    public private(set) ?float $sentAt = null;

    public function __construct(private readonly RequestPacer $pacer) {}

    public function reserve(string $origin, float $maxWaitSeconds): ?float
    {
        $wait = $this->pacer->reserve($origin, $maxWaitSeconds);

        if ($this->sentAt === null && $wait !== null && $wait < $maxWaitSeconds) {
            $this->sentAt = microtime(true) + max(0.0, $wait);
        }

        return $wait;
    }
}
```

`withPacer()` returns a copy of the client, so the recorder lives for
one call and never on `AppScope`:

```{code-block} php
$recorder = new FirstSendRecorder($this->pacer);
$response = $this->http->withPacer($recorder)->post('/shipments', $payload)->throw();
$this->shipments->markSent($shipmentId, $recorder->sentAt);
```

`$this->pacer` is the pacer the client was built with. The value is the
worker's clock plus the slot, to the event loop's timer precision. A
retry also waits out its backoff, which the pacer does not see, so the
recorder reports the first attempt only.

### Unique jobs

To keep at most one job per key queued or running, insert a claim row
under a unique key and push the job in the same transaction with
`kinetis/queue-sql`'s `SqlQueue::pushOn()` ({doc}`queue-sql`'s
"Enqueueing inside a transaction"). A second push for the same key fails
on the unique key and rolls back with its job:

```{code-block} sql
CREATE TABLE job_claims (claim_key VARCHAR(191) PRIMARY KEY);
```

```{code-block} php
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\QueryException;

try {
    $this->transactions->transaction($this->db, function (SqlTransaction $tx) use ($customerId): void {
        $tx->execute('INSERT INTO job_claims (claim_key) VALUES (?)', ["sync-customer:{$customerId}"]);
        $this->queue->pushOn($tx, new SyncCustomer($customerId));
    });
} catch (QueryException $e) {
    if (!$e->isUniqueViolation()) {
        throw $e;
    }
    // Already queued or running.
}
```

The job deletes its claim when it finishes, in whichever attempt that
is: `DELETE FROM job_claims WHERE claim_key = ?` at the end of
`handle()`, in the same transaction as its effect where it has one. A
job that fails permanently keeps its claim until the application
deletes it, for example from a `JobFailedPermanently` listener
({doc}`events`). On any other backend the claim and the push cannot be
one atomic step: a push that fails, or whose outcome is unknown, after
the claim committed leaves a claim with no job behind it.

(recipes-due-work)=

### Work that falls due

When the due time comes from data, such as a reminder 30 minutes before
each stored event, a fixed schedule entry cannot name it. Run one short
command every minute instead. `#[Schedule]` from {doc}`scheduler` is the
timer below; a cron entry, a systemd timer or a scheduled ECS task
({doc}`cli`'s "Running commands on a schedule") works the same way. The
command claims each due row and pushes one job for it; a queue worker
does the work.

```{code-block} sql
CREATE TABLE events (
    id                  BIGINT PRIMARY KEY,
    starts_at           DATETIME NOT NULL, -- UTC; TIMESTAMP on Postgres
    reminder_claimed_at DATETIME NULL
);
```

```{code-block} php
namespace App\Console;

use App\Jobs\SendEventReminder;
use DateTimeZone;
use Kinetis\Console\Attributes\Command;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;
use Kinetis\QueueSql\SqlQueue;
use Kinetis\Scheduler\Attributes\Schedule;
use Psr\Clock\ClockInterface;

#[Schedule(cron: '* * * * *', command: 'app:dispatch-reminders')]
final readonly class DispatchEventReminders
{
    public function __construct(
        private SqlLink $db,
        private TransactionGuard $transactions,
        private SqlQueue $queue,
        private ClockInterface $clock,
    ) {}

    #[Command('app:dispatch-reminders', description: 'Queues a reminder for each event starting within 30 minutes')]
    public function run(): int
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $due = $this->db->execute(
            'SELECT id FROM events
              WHERE starts_at > ? AND starts_at <= ? AND reminder_claimed_at IS NULL
              ORDER BY starts_at LIMIT 500',
            [$now->format('Y-m-d H:i:s'), $now->modify('+30 minutes')->format('Y-m-d H:i:s')],
        );

        foreach ($due as $row) {
            $this->transactions->transaction($this->db, function (SqlTransaction $tx) use ($row, $now): void {
                $claimed = $tx->execute(
                    'UPDATE events SET reminder_claimed_at = ? WHERE id = ? AND reminder_claimed_at IS NULL',
                    [$now->format('Y-m-d H:i:s'), $row['id']],
                )->getRowCount();

                if ($claimed === 1) {
                    $this->queue->pushOn($tx, new SendEventReminder((int) $row['id']));
                }
            });
        }

        return 0;
    }
}
```

The clock is the `ClockInterface` binding from {ref}`recipes-clock`,
and `SendEventReminder` is an ordinary {doc}`queue` job. `SqlQueue` must be registered under its own
class as {doc}`queue-sql`'s "Enqueueing inside a transaction" shows.

- **One claim per row.** The conditional `UPDATE` affects one row for
  exactly one transaction. A run that overlaps the previous one, a
  retried run, or a timer that fires twice, finds `reminder_claimed_at`
  already set and pushes nothing, so the timer needs no lock of its own. `pushOn()` puts
  the job on the claim's transaction, so a claimed row always has its
  job. On another backend the claim commits before `push()`, with the
  gap "Unique jobs" above describes.
- **Late, not lost.** A row stays due until a run claims it, so a missed
  minute is picked up by the next run. `starts_at > ?` skips events that
  started while no run claimed them; drop it if those must still run.
  `LIMIT` bounds one run, and the next minute takes the rest.
- **UTC throughout.** Store due times as UTC wall-clock values and
  compute every cutoff in PHP from the UTC clock, as
  {doc}`queue-sql`'s "Stored times" does for the queue's own columns. A
  comparison with the database's `NOW()` depends on the session time
  zone.
- **The job still runs at least once.** `SendEventReminder` follows
  "Queue job with retry/idempotency considerations" above, and checks
  the event again, since it can be cancelled between claim and run.

Test the command through `TestApplication::command()` ({doc}`testing`'s
"Testing a command") with a fixed clock registered as a test double, and
run it twice to prove the claim. In an `ApplicationTestCase`:

```{code-block} php
protected function registerTestDoubles(AppScope $app, Config $config): void
{
    $app->instance(ClockInterface::class, new FixedClock(new DateTimeImmutable('2026-03-01 09:00:00', new DateTimeZone('UTC'))));
}

public function test_each_due_reminder_is_queued_once(): void
{
    $db = $this->app->get(SqlLink::class);
    $db->execute("INSERT INTO events (id, starts_at) VALUES (1, '2026-03-01 09:20:00'), (2, '2026-03-01 10:00:00')");

    self::assertSame(0, $this->application->command('app:dispatch-reminders')->exitCode);
    self::assertSame(0, $this->application->command('app:dispatch-reminders')->exitCode);

    self::assertSame(1, $db->execute('SELECT id FROM kinetis_queue_jobs')->getRowCount());
    self::assertNull($db->execute('SELECT reminder_claimed_at FROM events WHERE id = 2')->fetchRow()['reminder_claimed_at']);
}
```

`FixedClock` is the application's test `ClockInterface`. Isolate `events` and
`kinetis_queue_jobs` between tests as {doc}`testing`'s "Testing against
a database" describes.

### At most N concurrent jobs of a type

A worker runs one job at a time. Push the type to a queue of its own and
run N workers whose `--queue` lists it; no other worker lists it
({doc}`queue`'s "Prioritize with named queues"):

```{code-block} sh
vendor/bin/kinetis queue:work --queue=exports
```

### Migrations

The `migrate` commands already serialize across processes:
`MigrationRunner` holds a session-scoped advisory lock for the whole run
({doc}`migrations`).

## See also

- {doc}`agent-workflow`: establishing installed versions and routing a
  task here in the first place.
- {doc}`agent-correctness`: the review checklist once a change is made.
