# Performance tuning

Kinetis exposes three capacity knobs that multiply into one deployment
envelope: worker count, per-worker connection pool width, and the
database server's own limits behind them. This page covers how they
interact, what saturates first under each workload shape, and which
numbers to read before turning anything. Database-side tuning itself
belongs to your database's documentation; what's here is the
interaction surface. The figures quoted come from load testing a
FrankenPHP worker on an 8-vCPU application host against a dedicated
MySQL 8.4 host with sub-millisecond round trips: the connection-budget
formula below applies identically to RoadRunner's worker *processes*,
but the specific tuning ratios (thread/process count relative to
vCPUs, connections per worker) haven't been separately measured there
and shouldn't be assumed to transfer unchanged.

Read {doc}`kinetis-http-server`'s "Database connections" (under FrankenPHP,
{doc}`runtime-adapters`'s "Sizing FrankenPHP's worker threads") and
{doc}`persistence`'s "Sizing `maxConnections` under worker mode" first. This page builds on both. The fan-out figures assume the native
drivers a persistent worker selects; {ref}`concurrency-overlap` shows
which runtimes and clients overlap at all.

The Kinetis HTTP server and the AMPHP runtime run as CLI PHP, where
opcache and the JIT are off by default. Enable both:
{ref}`PHP settings <php-settings>` in {doc}`kinetis-http-server` lists the
settings, which apply to both runtimes.

## The connection budget

Under a persistent worker (the Kinetis HTTP server, the AMPHP runtime,
FrankenPHP or RoadRunner), every worker builds its own connection pool
(one per server process under the Kinetis HTTP server and AMPHP, a
thread under FrankenPHP, a separate process under RoadRunner), so the deployment's ceiling is a product, not a single
number:

```{code-block} text
workers × maxConnections  ≤  comfortably under the DB's max_connections
```

Pool width comes from `DB_MAX_CONNECTIONS` (connection-scoped, like
every `DB_*` key) or the `$poolOptions` argument to
`kinetis/database-bridge`'s `ConnectionFactory::fromConfig()`; worker count from your runtime's
own worker setting (`APP_CORES` under the Kinetis HTTP server and the
AMPHP runtime, which open every connection at boot, see
{doc}`kinetis-http-server`; `worker.num` under
FrankenPHP; `pool.num_workers` under RoadRunner).

"Comfortably" is doing real work in that sentence: leave room for
migrations, monitoring agents, a second app instance, and anything
else that connects. A concrete working point: on 8 vCPUs, **20 worker
threads × 12 connections = 240** against MySQL's default
`max_connections` of ~1000 is the joint optimum across read-heavy and
write-heavy routes. Overshooting the budget (64 threads × 20
connections = 1,280 against the same limit) is not a performance
problem but a correctness one: the surplus connection attempt is
*rejected*, and the failure arrives mid-request.

Two subtler ceilings sit below `max_connections`:

- **mysqli's poll limit.** The native MySQL driver waits on queries via
  `mysqli_poll()`, which is built on the C `select()` call inside
  ext-mysqlnd and cannot track file descriptors *numbered* above 1024.
  This is separate from, and not fixed by, the Revolt event-loop driver
  extensions described in {doc}`runtime-adapters`; it binds on the
  process-wide fd table, which under FrankenPHP also holds the Go
  server's own client sockets, and under the AMPHP runtime the process's
  own client sockets, up to `APP_MAX_CONNECTIONS`. What decides whether
  a connection is pollable is its descriptor *number at connect time*: a
  pool connecting lazily under load opens sockets numbered after every
  client socket the server already holds, so even a within-budget pool
  can land past the ceiling mid-burst; the failure arrives as
  `mysqli_poll()` warnings and failed queries under concurrency, never
  at low load. Warm the pool at worker boot instead
  (`DB_WARM_CONNECTIONS`, or `warmConnections` in `$poolOptions`; see
  {doc}`persistence`): connections opened before traffic exists claim
  low numbers and keep them for the process's lifetime. Keep the total
  mysqli connections in one process under ~1000 so a fully warmed pool
  fits below the ceiling at all: `worker threads × maxConnections` under
  FrankenPHP, where several threads share one process's fd table; just
  `maxConnections` under RoadRunner, where each worker is its own
  process with its own fd table. A connection with read replicas holds
  a pool per replica beside the primary's
  ({ref}`read replicas <read-replicas>`), so each `maxConnections` there
  counts `(1 + replicas) × maxConnections`. An AMPHP server process warms its whole
  pool at boot, before it accepts a client, so its connections take the
  low numbers; a process's `maxConnections` plus `APP_MAX_CONNECTIONS`
  is what its fd table holds under load.
- **Prepared-statement count (MySQL).** The PDO drivers cache
  prepared statements per connection (see {doc}`persistence`), and
  MySQL caps server-side statements globally via
  `max_prepared_stmt_count` (default 16,382). The relevant product is
  `connections × distinct statements per connection`: generous
  headroom at the budgets above, worth knowing about at very wide
  ones.

Under PHP-FPM the same budget exists with different names: one PDO
connection per FPM worker, so `pm.max_children` *is* your connection
count. An FPM pool of 128 static workers is 128 connections.

A pool that stays saturated past two seconds also fails the readiness
probe, because its check waits for a connection like any query; see
{ref}`runtime-adapters-readiness`.

## The server runtime

The Kinetis HTTP server ({doc}`kinetis-http-server`) is the runtime to
start from on a container or VM. It does the least work per request of
the Kinetis runtimes: a request on a kept-alive connection reaches the
application with one read on its socket and leaves with one write, and
the server builds the PSR-7 request lazily, from what it already
parsed. The AMPHP runtime runs the same process model, with the same
supervisor, settings and database pool, on AMPHP's HTTP server.

Under either, the connection budget above applies, and so do a few
settings of the server's own:

- **`APP_CORES`**: one server process per CPU the container may use.
  Each process runs one event loop on one core, so more processes than
  CPUs only add pools and context switches.
- **Keep-alive.** A new connection passes through the supervisor
  before a process takes it; a kept-alive one does not. Put a proxy
  that pools its upstream connections in front, and keep
  `APP_KEEPALIVE_TIMEOUT` above its idle timeout, so connections are
  reused rather than reopened.
- **`APP_MAX_CONNECTIONS`**: bounds the requests one process holds in
  flight, and so how many can wait for a pooled database connection at
  once.

## Observe before you tune

The knobs only help if you turn the one that's actually binding, and
the binding constraint is a property of your routes, not of the
framework. Three numbers, all cheap to get during a load test, answer
"who saturates first":

1. **Application CPU** (`top` on the app host). If it's pegged, more
   threads won't help: the work itself needs to get cheaper.
2. **Database CPU** (`top` on the DB host). If *it's* pegged while
   the app idles, no application-side knob will move throughput; see
   the write-heavy section below.
3. **In-flight database work** (`SHOW GLOBAL STATUS LIKE
   'Threads_running'` on MySQL, `SELECT count(*) FROM
   pg_stat_activity WHERE state = 'active'` on Postgres). Tens of
   *running* (not merely connected) threads on a modest DB host
   means the database is queueing your queries internally; sending
   more concurrency adds latency, not throughput.

Read all three before turning anything: "add more threads" and "the
CPU must be full somewhere" are both instincts that measurement
regularly contradicts.

## Tuning by workload shape

**Read-heavy fan-out** (many independent `SELECT`s per request via
`concurrently()`): this shape rewards width on both axes, with threads
at 2 to 3× vCPUs and a pool wide enough that a typical request's fan-out
doesn't queue inside it. A 20-query route keeps gaining from pool
width all the way to 20 connections per thread; reads scale until one
of the two CPUs is full. When the fan-out is plain statements
on one link, run it through `executeAll()`
({ref}`concurrency-execute-all`) rather than `concurrently()`: the
statements stay in flight from the request's own Fiber, so a worker's
memory no longer peaks with a Fiber per query. Pool width governs the
overlap either way.

**Write-heavy** (per-row `UPDATE`/`INSERT` fan-outs): the opposite.
The database's write path (row locks, index maintenance, the redo
log and its group commit) saturates long before either CPU count
suggests. Past roughly 8 connections per thread, additional write
concurrency *reduces* total throughput while the DB host runs at ~95%
CPU. Capping how many writes each individual request has in flight
does not help (contention tracks **total** in-flight writes across
all requests, not any one request's share), so the levers for
DB-bound write throughput are on the database side: hardware, schema,
batching semantics, and the durability trade-offs of parameters like
`innodb_flush_log_at_trx_commit` or Postgres's `synchronous_commit`,
which are business decisions about crash-loss tolerance, not free
speed.

**Mixed** (most real applications): budget for the write ceiling,
spend the remainder on read width. The 20 × 12 working point above
comes from exactly this compromise: read fan-out routes want 20
connections, write routes want 8, and 12 holds both within a few
percent of their individual bests. When one route class truly
dominates your traffic, bias toward its optimum; the numbers are
close enough that precision beyond "width for reads, restraint for
writes" is noise.

## What not to tune

- **`DB_DRIVER`.** The `auto` split (native under worker mode, PDO
  under FPM) is itself a measured optimum. Under a worker, a 20-query
  fan-out completes in about 1.7 ms of wall time on the native driver
  against 3.7 ms on PDO: the queries genuinely overlap, which is the
  whole point of the driver. Under FPM the pool lives for one request,
  so it is built and discarded on every request, which is expensive: for
  the same 20 queries, `DB_MAX_CONNECTIONS` of 1, 4, 8 and 20 costs
  3.2, 4.3, 6.3 and 13.4 ms of CPU, against 2.3 ms for PDO's single
  connection. Forcing the async driver there pays for a pool a
  boot-and-die lifetime discards, and pays again for every connection
  it opens.
- **The mysqli poll window.** The native MySQL driver's 1 ms poll
  quantum looks like an obvious latency suspect against a
  sub-millisecond database, but it isn't: measured throughput is
  insensitive to it.
- **Event-loop driver extensions.** `ext-event`/`ext-uv` exist for
  PHP 8.5's fd-numbering ceiling ({doc}`runtime-adapters`'s "Install
  `ext-event`"), not throughput;
  measured performance is identical when both work. Replacing
  revolt/event-loop itself with the native event loop extension is a
  different change; {doc}`event-loop-extension` gives its published
  comparison.

## See also

- {doc}`kinetis-http-server`: the recommended runtime and its settings.
- {doc}`runtime-adapters`: worker-thread sizing and the event-loop
  fd ceiling this page's budget interacts with.
- {doc}`event-loop-extension`: the event loop in C, and what it gains
  over Revolt's drivers.
- {doc}`persistence`: the drivers, `maxConnections`, and the
  prepared-statement cache.
- {doc}`concurrency`: what `concurrently()` does and when its tasks
  overlap.
- {doc}`appendix-runtime`: what each database and network client waits
  on inside a task.
