# Appendix: Continuous Integration

This project's CI runs entirely on GitHub Actions: no separate CI
service to configure. A reference map of what runs on every push/PR
and what it checks, for the CI configuration itself, not the
framework's own code. Six workflow files under `.github/workflows/`
answer for a push to `main` or a pull request. Three run on every one of
them: `ci.yml`, `semgrep.yml` and `monorepo-validate.yml` (see
{doc}`appendix-contributing` for what it enforces). Three are
path-filtered on `packages/**` plus their own workflow file
(`integration.yml`, `infection.yml`, and `sonarqube.yml`, which also
watches `sonar-project.properties`), so a docs- or tooling-only change
gets no result from them at all, which is what
{doc}`appendix-contributing`'s release-gate section turns into a rule
about when a round can publish. `.github/dependabot.yml` sits alongside
them. Two more workflows exist but are out of this page's scope, since
neither runs on an ordinary push/PR: `deploy-docs.yml` (publishes
`docs/` to `kinetis.dev` on a push to `main`) and `release.yml` (gates
on the pushed commit's own results, then publishes each package's own
release repo and tags the release here as `<key>/v<version>`; see
{doc}`appendix-contributing`).

## `ci.yml`: static checks and unit tests, per package

One job per package (every package in `packages.manifest.json`, plus
`tools/`), matrixed across PHP 8.5 and 8.6 (`php:8.5.14-cli-alpine` and
`php:8.6.1-cli-alpine`) so every check below runs against both,
not just one, each running against the exact same Docker images used
for local development. The official PHP 8.6 images ship without
mbstring, so the job first builds the leg's image with it added. Every push to `main` runs the whole matrix,
whatever the push touched: a release round gates on this workflow having
succeeded at the exact commit it publishes, and it can publish a version
whose own push came earlier, so a commit that skipped the matrix would
leave the gate proving nothing about the package code being tagged. Pull
requests are path-filtered instead, `packages.manifest.json` included:
a version bump changes the manifest and nothing else, since the
generated `composer.json` carries no version field:

- `composer validate --strict`
- `composer install`
- `composer audit`: checks every installed dependency against the
  FriendsOfPHP security advisory database.
- PHPUnit: every package's own existing, fake-backed unit test suite.
  `kinetis/persistence` and `kinetis/database-bridge` run their suites in
  a container that compiles `ext-sockets` first: the native Postgres
  driver refuses to construct without it, and each suite constructs one.
  `kinetis/amphp-adapter` compiles it with `ext-pcntl` and `ext-intl`,
  and `kinetis/process-supervisor` with `ext-pcntl`, since the
  supervisor hands connections to the processes it forks.
  Only that step needs the extension: PHPStan and Psalm read each
  package's own stubs.
- PHPStan, level max with `phpstan/phpstan-strict-rules` and the
  stricter mixed, `#[\Override]`, callable-signature and array-offset
  checks, from each package's `phpstan.neon`.
- Psalm, `--taint-analysis`: data-flow analysis for injection-style
  bugs (SQL injection, XSS, ...), which PHPStan does not perform. Type
  strictness is PHPStan's, so each `psalm.xml` stays at
  `errorLevel="8"`. Results upload to GitHub's code-scanning tab as
  SARIF.
- Psalm taint sinks, in the `tools` leg: `tools/check-psalm-taint.php`
  plants a request value into each Kinetis sink annotated with
  `@psalm-taint-sink` (`SqlLink::query()` and `execute()`, the query
  builder's raw-fragment methods, and `HtmlResponse::create()`) and
  fails unless Psalm reports each one, and nothing for bound, cast or
  escaped values. A removed annotation fails the build.

A separate job builds the Sphinx documentation with `-W` (warnings fail
the build), so a broken docs page can't merge silently.

## `semgrep.yml`: pattern-based security scanning

`p/php`, `p/security-audit`, and `p/secrets` rulesets, scanning the
whole repository once (not per package: Semgrep doesn't need to know
about Composer package boundaries). Same SARIF upload as Psalm's.

These paths are suppressed in `.semgrepignore`, with the reasoning
recorded there:

- `packages/auth-jwt/tests/Fixtures/RsaKeyPair.php` and
  `UndersizedRsaKeyPair.php`: synthetic RSA key pairs generated solely
  to test RS256 verification and the undersized-key refusal, not real
  credentials.
- `packages/revolt-http-client/tests/Fixtures/reflect-server.php`: a
  test-only `php -S` server whose whole purpose is echoing the request
  back as JSON, so the echoed-request rule's XSS concern has no HTML
  context to apply to.
- `packages/revolt-http-client/tests/Fixtures/stream-server.php` and
  `packages/neuron/tests/Fixtures/provider-server.php`: test-only
  `php -S` servers that echo the request as JSON and take a temporary
  file path the test itself passes in.
- `tools/psalm-taint/planted/`: deliberate SQL and HTML injections,
  never executed, which the Psalm taint-sinks check requires Psalm to
  report.

`--error` gates the build on a real finding, failing the workflow rather
than only reporting it.

## `integration.yml`: real backends, not fakes

A fake settles what pure PHP decides (an argument rejected, an envelope
encoded, a settlement fenced against a scripted link), and every class
below carries a `ci.yml` suite for exactly that. It settles nothing
about the backend: whether `FOR UPDATE SKIP LOCKED` holds under
contention, whether a killed worker's lease comes back, whether a
`MOVED` redirect lands where the slot map says. That half runs here,
against the real thing.

They arrive in two shapes. A standalone PHP script under
`tests-integration/` is the linear form (push, pop, settle, assert)
and carries the queue, mailer, OpenSearch, LocalStack and migration
checks. An env-gated PHPUnit suite under `tests/Integration/` is the
other, for cases that want fixtures and per-test setup: `persistence`'s
drivers and TLS, `redis`/`cache-redis`'s cluster routing, `session`'s
store rules, `query-builder`'s cursor pagination and server-dependent
SQL, `orm`'s entity reads and flushes. It skips itself when the backend variables are unset, which is what
keeps an ordinary `ci.yml` run database-free, and the same files run
again under coverage in `sonarqube.yml`. `query-builder` uses both forms; the conformance
suites are the second. The entries below name what each job covers
rather than which form it took.

- **`query-builder`** (MySQL 9.7, MariaDB 11.4, Postgres 18):
  `Query::get()`/`first()`/`count()`/`insertGetId()`/`update()`/
  `delete()`/`join()`/`paginate()`/`cursorPaginate()`, the null
  predicate forms (`IS NULL`/`IS NOT NULL`), and the SQL whose acceptance
  or result depends on the server: an offset without a limit, set
  operations and their counts, recursive CTEs and insert-select,
  insert-or-ignore, upsert row counts, a 65,535-parameter batch, lock
  wait modes under contention, the MySQL-family limited `IN` refusal,
  correlated subqueries with arithmetic writes, and a `RowValues` round
  trip into a DTO.
- **`orm`** (MySQL 9.7, MariaDB 11.4, Postgres 18): entity reads and
  flushes through each family's native and PDO driver: every mapped type
  from that driver's own row spelling, converted predicates, one identity
  shared by `find()`, `get()`, `paginate()` and `cursorPaginate()`, a UUID
  identifier looked up in different letter case resolving to the object
  already held, inserts with assigned and generated identifiers, updates
  and deletes, an update writing the values its row already holds, a
  unique-key failure rolled back and then retried, and two managers
  holding one versioned row: the stale writer's update conflicting, again
  on a repeated flush, until it clears, reloads and reapplies it, and a
  stale delete conflicting; and a transaction session whose locking entity
  read holds its row through the session's flush until COMMIT, probed from
  a second client with `NOWAIT` so contention never waits; and
  relationships: nested and nullable targets loaded into one identity
  map, a locking read that locks its root row and not the author it loads,
  a committed reassignment loaded by a new manager, and a flush whose
  DELETE of a referenced author fails on the database's foreign key and
  rolls back the insert before it; and inverse relationships: a nullable
  `#[HasOne]` without a row, a non-nullable one refusing a missing and a
  duplicate row, empty and multiple `#[HasMany]` lists in identifier
  order from rows inserted out of order, a mixed nested path resolving
  into one identity map, a locking read that locks its root author and
  not the posts it loads, and a committed reassignment observed by a new
  manager's `#[HasMany]`; and aggregates: a new graph inserted in
  dependency order with the keys its inserts generated, a nullable
  self-reference inserted as `NULL` and fixed up inside one transaction,
  an owned `#[HasOne]` replacement freeing its unique slot before the
  replacement takes it, an aggregate removal deleting children before
  their owner behind real foreign keys, and a failure after a fix-up
  rolling the whole graph back; and `#[ManyToMany]`: a join row taking
  the keys the inserts at both of its ends generated, a loaded diff
  writing only the pairs that changed, the join table's foreign keys
  refusing a linked target's DELETE and an owner's until its join rows
  go first, a duplicate pair failing on the unique key, rolling the
  flush back with its join work still pending, and committing once the
  conflicting row is gone, and two writers replacing one versioned
  owner's membership, where the second conflicts on that owner's version
  rather than merging into the first's.
- **`queue-redis`** (Redis 8) covers `RedisQueue`: push/pop/ack/release/fail,
  attempts, priority queues, plus four dedicated scripts beside the main
  one: ten concurrent processes racing for one delayed job, two
  byte-identical payloads staying two jobs, a killed worker's lease
  reclaimed and redelivered, and delayed promotion staying inside its
  batch bound.
- **`queue-sql`** (MySQL 9.7, MariaDB 11.4) covers `SqlQueue`: the same
  push/pop/ack/release/fail surface over `FOR UPDATE SKIP LOCKED`,
  reservation tokens, and priority ordering.
- **`queue-failed-jobs`** (MySQL 9.7 or MariaDB 11.4, plus Postgres 18)
  covers `SqlFailedJobStore` over the shipped migration stubs on both
  engines: record/find/list/forget/prune, keyset paging across records
  failed in the same second, the connection and queue filters, and the
  store on a named database connection distinct from `default`; then
  `tests-integration/run.php` retries a record onto a named queue
  connection backed by `kinetis/queue-sql` and pops it back.
- **`scheduler`** (MySQL 9.7 or MariaDB 11.4, plus Postgres 18) covers the
  `kinetis_schedule_claims` stubs on both engines: two schedulers on
  the native asynchronous drivers racing for the same slots end with one
  claim and one push per slot, a failed push leaves no claim, and claims
  more than a day older than a slot are deleted; then
  `tests-integration/run.php` races the two with `kinetis/queue-sql` and
  counts one queued row per slot.
- **`queue-rabbitmq`** (RabbitMQ) covers `RabbitMqQueue`: push/pop/ack/
  release/fail, `maxAttempts` round-tripping through message headers,
  priority cycling across two real queues, real delays through the delay
  ladder (a three-second delay pushed behind a ten-minute one coming due
  on its own wait, `size()`/`clear()` reaching both from a connection
  that never pushed them, and the delay ceiling rejected), and
  `release()` leaving a job unacked when the broker doesn't confirm the
  replacement. Its own dedicated job, never sharing a process with
  anything else.
- **`persistence-and-cache-redis`** (MySQL 9.7, MariaDB 11.4, Postgres 18,
  Redis 8) covers `kinetis/persistence`'s `TransactionGuard`: commit/
  rollback/`rollbackDangling()`; `kinetis/cache-redis`'s
  `RedisSimpleCache`: the full PSR-16 surface, TTL expiry, and the
  conditional `replace()`; `kinetis/session`'s `SqlSessionStore` and
  `RedisSessionStore`: the terminal update rule, which rests on MySQL's
  changed-row count and Redis's `SET ... XX` refusal. None of these
  classes lives in core (see {doc}`persistence`, {doc}`session` and
  {doc}`appendix-packages`).
- **`mailer`** (Mailpit) covers `MailerFactory`: a real SMTP send, read back
  through the mail server's own API.
- **`search-opensearch`** (two real OpenSearch containers, one with the
  security plugin disabled and one enabled with a self-signed
  certificate) covers `OpenSearchClientFactory`: index/search/delete against
  the first, reached over `http` with `SEARCH_OPENSEARCH_PLAINTEXT=true`,
  and the same five `SearchClient` calls the Elasticsearch job runs, so
  the engine-neutral contract is proven on a live cluster of each engine,
  plus a real download abandoned past
  `SEARCH_OPENSEARCH_MAX_RESPONSE_BYTES`;
  an unauthenticated request rejected, a correctly Basic-authenticated
  request succeeding, and the default `SEARCH_OPENSEARCH_VERIFY_PEER=true`
  rejecting the self-signed certificate, against the second.
- **`search-elasticsearch`** (two real Elasticsearch containers per
  matrix leg, one with security disabled and one enabled; legs for
  clusters 9.x and 8.19, each with the matching client major, since a
  9.x client's `compatible-with=9` is rejected by an 8.x cluster)
  covers `ElasticsearchClientFactory`: index/search/delete, the `SearchClient`
  calls, and a real download abandoned past
  `SEARCH_ELASTICSEARCH_MAX_RESPONSE_BYTES` against the first; against the second, an
  unauthenticated request and a wrong password both rejected, Basic auth
  succeeding, and an API key created over the authenticated client then
  used as the only credential. Peer verification and the plain-HTTP
  opt-in belong to `kinetis/search`'s transport and are covered by the
  `search-opensearch` job's self-signed cluster rather than a second
  time here.
- **`migrations`** (MySQL 9.7, MariaDB 11.4, Postgres 18) covers
  `MigrationRunner`/`SqlMigrationRepository`: migrate/status/rollback
  against a real fixture migration file, and the
  `migrate`/`migrate:status`/`migrate:rollback` commands run the way `bin/kinetis`
  runs them (output and events) against MySQL, and with a
  `migrations/reporting/` partition on Postgres beside the MySQL default,
  neither database receiving the other's migrations or ledger rows.
- **`localstack`** (LocalStack: SQS + S3) covers `SqsQueue`: push/pop/ack/
  release/fail, `maxAttempts`, priority queues; `S3FilesystemFactory`:
  write/read/exists/list/copy/move/delete/deleteDirectory over the
  plain-HTTP endpoint its opt-in covers; `DirectUploads`: a multipart
  POST read back through the same prefixed connection, and an
  over-range body and a tampered key refused. LocalStack does not
  verify a POST signature, so the signature rests on the unit suite's
  AWS test vector.
- **`redis-cluster`** (`grokzen/redis-cluster`, 3 masters + 3 replicas)
  covers `kinetis/redis`'s `ClusterClient`: keys routed to the master that owns
  them, `nodes()` against the live topology, and forced migrations
  exercising `-MOVED`, `-ASK`, an `ASK`-redirected script, and a
  `MOVED`-then-`ASK` sequence inside one operation. `kinetis/cache-redis`
  then covers the PSR-16 surface across shards and a `clear()` that scans
  every master while leaving other keys alone. Each case restores the
  slots it changes. The job runs the suite twice against one cluster to
  enforce that isolation.
- **`runtime-conformance`** (matrix: a `dunglas/frankenphp` worker behind
  Caddy; `php:8.5.14-fpm-alpine` behind `nginx:alpine`) runs the shared runtime
  adapter conformance suite (`Kinetis\Testing\Runtime`, see
  {doc}`testing`) against each real SAPI, where the committed framework
  suite can only spawn `php -S`. The same shape as the local
  verification: the SAPI serving the conformance fixture (one FrankenPHP
  container; nginx plus a PHP-FPM container for the FPM leg), and a
  `php:8.5.14-cli-alpine` runner on the same Docker network executing
  `RemoteSuperglobalsConformanceTest` against it, every container
  mounting the checkout at `/app` so the fixture's state directory is
  one path on every side. Readiness is the fixture's own
  `/__conformance/ready` answering 204 through the full adapter path,
  not a TCP accept: nginx listens before the FPM pool behind it does. Exercises each SAPI's own superglobal population, header
  folding, client address, request identity, form/binary bodies (under
  the `enable_post_data_reading=0` the Kinetis SAPI adapters require, so
  the body each parses is the client's own), the `400` for a body it
  cannot parse and the `413` for one past a `Kinetis\Http\Form\FormLimits`
  ceiling, and, timed on the wire,
  incremental streaming, which is why the nginx fixture sets
  `fastcgi_buffering off`: with the default on, the stream arrives as
  one lump and the case fails, as verified.
- **`roadrunner-conformance`** runs the same shared suite against
  `Kinetis\RoadRunnerAdapter\RoadRunnerAdapter`, structurally simpler
  than `runtime-conformance` above: `RoadRunnerDriver` spawns a real
  `rr serve` process (which spawns the PHP worker as its own child)
  directly from inside the test run, so this job needs no separate SAPI
  container or Docker network: one runner, `shivammathur/setup-php`
  providing a real, prebuilt `ext-sockets` (it compiles under Alpine
  too, just not worth doing here; see {doc}`runtime-adapters`), a real
  binary fetched via `roadrunner/cli`'s `vendor/bin/rr get-binary`,
  and the suite itself. The whole suite runs, unfiltered: the one
  behavior this environment cannot deliver (cookie order, lost to a Go
  map) is declared by `RoadRunnerDriver` and asserted in both
  directions by the shared suite, so it is covered here rather than
  skipped. It is disclosed in `RoadRunnerAdapter`'s own docblock and
  {doc}`runtime-adapters`.
- **`amphp-runtime`** (matrix: PHP 8.5 and 8.6 on the bare runner, with
  `mysqli`, `intl`, `pcntl`, `posix` and `sockets`; two MySQL 8.4
  services, the second as a read replica) runs `kinetis/amphp-adapter`'s
  whole suite with `MYSQL_HOST` and `MYSQL_REPLICA_HOST` set. Its integration tests start the installed
  `vendor/bin/kinetis-amphp` over a throwaway project as real server
  processes and talk to them over TCP:
  `RuntimeTest` sends overlapping requests through the real pipeline
  (identity, locale and trace context per request, `HEAD`, the `413`,
  draining and the closed listener on `SIGTERM`, the restart of a killed
  process), `StreamingTest` streams responses to real clients (head
  before body, heartbeats past AMPHP's default stream timeout, a client
  that does not read, one that leaves, an emitter that fails), and
  `DatabaseTest`,
  skipped in `ci.yml` without MySQL, checks the pool every process opens
  at boot, overlapping transactions on two processes, and overlapping
  `GET` requests on one process where the ones that write move to the
  primary while the others keep reading the replica.
  `SupervisorDispatchTest` runs the supervisor over real AMPHP server
  processes and keep-alive connections for the spread of connections
  across them. kinetis/process-supervisor's own `SupervisorTest`, which
  runs the supervisor over scripted children for its restart backoff,
  its stop after repeated boot failures, and its exit status, runs in
  `ci.yml`. The same job then runs `kinetis/http-server`'s whole suite
  with `MYSQL_HOST` set: its `RuntimeTest`, `StreamingTest` and
  `DatabaseTest` hold `vendor/bin/kinetis-serve` to the same contracts,
  and its `ConnectionTest` drives connections over socket pairs for
  pipelining, framing refusals, the body ceiling and Fiber affinity.
- **`read-replicas`** (matrix: PHP 8.5 and 8.6 on the bare runner; a
  primary and a replica server each for MySQL 9.7 and Postgres 18, every
  server holding a marker row naming itself) runs
  `kinetis/database-bridge`'s `ReadReplicaTest` on the native and PDO
  drivers of both dialects: safe requests read the replica until they
  write and unsafe ones use the primary; with the `primary` fallback an
  unreachable replica costs no request a connect and the first failed
  read moves to the primary; with the `fail` fallback an unreachable
  replica fails the boot and a read on it fails.
- **`orm-runtime`** (matrix: a `dunglas/frankenphp` worker; `php:8.5.14-fpm-alpine`
  behind `nginx:alpine`; MySQL 9.7 as a service) runs `kinetis/database-bridge`'s
  `OrmWorkerSequenceTest` against `tests/Fixtures/OrmWorker/index.php`,
  which puts the bridge's `PackageBootstrap` behind a `Kernel` under the
  detected adapter. The first request loads a row through its
  request-scoped `EntityManager`, changes it without flushing and waits on
  `SELECT SLEEP(0.2)` beside a `LoopLiveness` sentinel; the test reads the
  row on its own connection; the second request loads it through its own
  manager. Both reads must find the stored value. The FrankenPHP leg runs
  one worker thread and requires one interpreter to answer both requests,
  the native `MysqliAsyncClient`, a sentinel that turned, and the first
  request's manager gone by the second request; the FPM leg requires a
  fresh script per request, the PDO client and a sentinel that did not
  turn. Each PHP container installs `mysqli` and `pdo_mysql` before its
  server starts, and the test runs inside it.
- **`pingpong`** is not a package's own real-backend script like every
  job above but the real `docker compose up --build` stack (`app`, `mysql`,
  `redis`, `soketi`, `migrate`, `queue-worker`, `scheduler`) brought up from
  cold and exercised over real HTTP/SQL. `COMPOSE_FILE` puts this
  repo's `docker-compose.monorepo.yml` on top of the package's own
  standalone compose file, so the stack runs against the sibling
  checkouts; every step is otherwise the command it would be against the
  released package. `GET /` (200), a real
  `POST /pong/direct` request checked against the resulting database row
  going straight to `ponged`, a real `POST /pong/queued` request checked
  as `pending` immediately and polled until the separate `queue-worker`
  container ponged it, and a `cron`-scenario row, which the `scheduler`
  container enqueues and the `queue-worker` creates and pongs with no
  HTTP request involved at all, polled the same way.

`query-builder`, `orm`, `queue-sql`, `queue-failed-jobs`, `scheduler`,
`persistence-and-cache-redis`, and `migrations` each run twice (once against MySQL, once against
MariaDB) via a matrix over the database image, not separate jobs or
duplicated scripts. Only the service container's image and health-check
command (`mysqladmin` vs. `mariadb-admin`) differ between the two matrix
entries.

Every job above except `pingpong`, `runtime-conformance`, `orm-runtime`,
and `roadrunner-conformance` also runs across PHP 8.5 and 8.6, the same
matrix `ci.yml` uses, so real-backend correctness is checked against
both, not just one. Those four each exercise a real multi-container
stack or, in `roadrunner-conformance`'s case, a fixed PHP version chosen
to match the `ext-sockets` requirement rather than a bare per-package
PHP matrix.
Jobs on the bare runner get PHP from `shivammathur/setup-php`, which
selects a minor version, not a patch release; the container images are
pinned to exact patch releases.

`redis-cluster` is the one job that runs the job itself inside a
`container:` rather than on the bare runner: a real multi-node Redis
Cluster advertises each node's own container-internal address for both
inter-node gossip and client MOVED-redirects, and only a job attached to
the same Docker network as the service container can reach that address
directly. PHP/Composer run directly inside the step for this job, rather
than through a nested `docker run` the way every other job here invokes
them, since a job container has no Docker-in-Docker socket available by
default.

`mcp-conformance` is the one job that does not gate a merge
(`continue-on-error`). It serves the reference tools and resources in
`packages/mcp/tests/Conformance/` with `php -S` and runs the pinned
`@modelcontextprotocol/conformance` suite against them, once per MCP
revision and once for the `io.modelcontextprotocol/tasks` extension's
scenarios, each run on its own with `--scenario`. The fixture's task
tools run through `kinetis/mcp-tasks` on a Postgres service, migrated
from the installed packages' stubs, with queue workers started beside
the server. Each matrix entry has an expected-failures baseline beside
the fixture, `baseline-<suite>.yml`, naming every scenario or check the
server fails by design, with the reason. A scenario that newly fails, or
one in the baseline that starts passing, fails the run. Run it locally
by following the job's steps.

## `infection.yml`: mutation testing

Mutates source code (flipping a comparison, removing a statement,
incrementing a constant, ...) and re-runs the covering tests per
mutant: a mutant the suite doesn't catch ("escaped") is a gap in
assertion rigor, not just a coverage gap.

One matrix job per package carrying its own `infection.json5`. The
framework (`core`) is split into `core-*` shards along its top-level
`src/` directories: the Infection step maps every top-level `src/` entry
to exactly one shard, and an unassigned entry fails every shard. Each
shard runs the framework's whole PHPUnit suite for coverage and mutates
only its own directories.
`kinetis/pingpong` has none (it is a demo application, read as example
code rather than called as an API), and `tools/` is the monorepo's own
tooling rather than a published package. Each job runs
`composer install`, then Infection with PCOV as the coverage driver,
gated on `--min-msi`/`--min-covered-msi`: a real, non-zero threshold per
package, set with a margin below that package's own measured score.
`kinetis/persistence`, `kinetis/database-bridge` and
`kinetis/amphp-adapter` compile `ext-sockets` into that container
first, for the same requirement their `ci.yml` suites carry above. Runs
on PHP 8.5 only, not matrixed across 8.5/8.6 like
`ci.yml`/`integration.yml`: PCOV has no release that builds on PHP 8.6.

On a pull request, a package whose own `src/` is unchanged relative to
the base branch skips its job, and every package the PR does change is
mutated in full. A framework shard applies the same rule to its own
directories. The thresholds are measured against a whole package's, or
a whole shard's, mutant set and are only meaningful against it, so a
changed-lines subset is never scored against them. Every push to `main`
runs the same full suite.

Thresholds are as declared in `infection.yml`, which is the authority. A
package's current score is whatever its own job last reported, and sits
above the number here by design:

| Package | min-msi / min-covered-msi |
|---|---|
| `amphp-adapter` | 70% |
| `auth` | 70% |
| `auth-jwt` | 60% |
| `authorization` | 90% |
| `aws-sigv4` | 90% |
| `bref-adapter` | 70% |
| `broadcasting` | 75% |
| `cache-redis` | 75% |
| `core-cache` | 75% |
| `core-http` | 75% |
| `core-kernel` | 75% |
| `core-testing` | 75% |
| `core-validation` | 85% |
| `database-bridge` | 60% |
| `http-server` | 70% (provisional, not measured: set from the score its first Infection run reports) |
| `mailer` | 90% |
| `mcp` | 75% |
| `mcp-docs` | 60% |
| `migrations` | 75% |
| `neuron` | 60% (provisional, not measured: set from the score its first Infection run reports) |
| `orbitron` | 70% |
| `orm` | 60% |
| `persistence` | 75% |
| `process-supervisor` | 70% (provisional, not measured: set from the score its first Infection run reports) |
| `query-builder` | 80% |
| `queue` | 60% |
| `queue-failed-jobs` | 50% |
| `queue-rabbitmq` | 50% |
| `queue-redis` | 55% |
| `queue-sql` | 50% |
| `queue-sqs` | 55% |
| `redis` | 60% |
| `revolt-http-client` | 75% |
| `roadrunner-adapter` | 85% |
| `scheduler` | 50% (provisional, not measured: set from the score its first Infection run reports) |
| `search` | 60% |
| `search-elasticsearch` | 60% |
| `search-opensearch` | 70% |
| `session` | 65% |
| `skeleton` | 90% |
| `storage` | 90% |
| `storage-s3` | 15% |
| `telemetry` | 70% |
| `views` | 60% |
| `views-latte` | 60% |
| `views-php` | 60% |
| `views-twig` | 60% |

`queue-sqs` and `storage-s3` carry the lowest floors. Neither
`infection.json5` excludes anything, so both mutate all of `src` and
each floor is what that whole set measured.

## `sonarqube.yml`: SonarQube Cloud

A repo-wide static-analysis and coverage pass via the official
`SonarSource/sonarqube-scan-action`, configured by
`sonar-project.properties` at the repo root (source paths spanning
core's `src/` plus every satellite package's own `src/`).

Runs PHPUnit with PCOV coverage for core and every satellite package
with a PHPUnit suite, feeding the resulting Clover reports into the
scan via `sonar.php.coverage.reportPaths`, on PHP 8.5 only, not
matrixed across 8.5/8.6 like `ci.yml`/`integration.yml`, for the same
PCOV reason as `infection.yml`. This job brings
up MySQL, Postgres, a single Redis and a Redis Cluster of its own, for
one reason: `kinetis/persistence`'s and `kinetis/cache-redis`'s
env-gated `tests/Integration` suites have to run *under PCOV here* for
the driver and cluster code they exercise to count as measured coverage.
Without them those tests skip and that code reads as uncovered.

`sonar.coverage.exclusions` names the classes whose behavior a real
backend decides: `RedisQueue`, `SqlQueue`, `SqsQueue` and its
`SqsQueueException`, `RabbitMqQueue`, `RedisSessionStore`, plus the thin
wiring around them: `kinetis/queue`'s and `kinetis/database-bridge`'s
`PackageBootstrap`, `queue:work`, and `kinetis/migrations`'
`migrate*` console commands. Each still carries its own PHPUnit suite for the part pure PHP
can decide; what the exclusion keeps out of the metric is the rest,
which `integration.yml` proves against a live container and no
line-coverage number here can speak for.

One pair of files with known, structural duplication (the mysqli and
pgsql drivers, whose pooling logic isn't trait-compatible without
widening production connection-handling signatures) is excluded from
duplication detection via `sonar.cpd.exclusions`, with the reasoning
recorded inline in `sonar-project.properties` itself.

Requires a `SONAR_TOKEN` repository secret from the project's own
SonarCloud dashboard; analysis method is "With GitHub Actions."

## `dependabot.yml`

One weekly `composer` entry covers `tools/` and every `packages/*`
directory, so a new package is watched without editing this file. Its
group uses `group-by: dependency-name`: one release of a dependency opens
a single pull request across every directory that requires it, not one
per package. A second weekly entry groups every `github-actions` update
for the workflow files into one pull request. A dependency pull request
re-runs every workflow above against it before a human ever looks at
it.

A pull request that only refreshes `composer.lock` files needs no
version bump, because `validate-manifest.php`'s content-bump check
exempts the lock, so it can merge as it stands. Raising a constraint
floor is an ordinary change instead: it edits `packages.manifest.json`,
bumps each touched package once, regenerates `composer.json`, and
refreshes the locks.

## See also

- {doc}`appendix`: the same reference map for core, by namespace.
- {doc}`appendix-packages`: the same reference map for every satellite
  package, by namespace.
- {doc}`appendix-contributing`: how to run these checks locally before
  pushing, and how `monorepo-validate.yml`'s enforcement actually works.
- {doc}`testing`: `TestClient`, for exercising a `Kernel` end-to-end in
  a consumer's own test suite.
