# Appendix: Configuration Reference

Every key Kinetis and its packages read from the environment, the exact
mechanics behind a named connection, and why `.env` sits outside the AOT
cache. For the task-first path (`.env` loading, typed `Config` access,
and when a named connection is practically relevant) see {doc}`config`.

## Named connections

Any storage technology (Redis, a SQL database, and so on) can be
configured more than once under a name, alongside the usual unnamed
**default** connection. The name is inserted, uppercased, as a segment
right after the first underscore in the key:

```{code-block} text
REDIS_HOST=cache.internal         # default
REDIS_CACHE2_HOST=cache2.internal # named "cache2"

DB_HOST=db.internal               # default
DB_DB2_HOST=db2.internal          # named "db2"
```

`Config::scopedKey(string $key, string $connection = 'default'): string`
is the shared helper every technology's connection builder (see
{doc}`persistence` for `kinetis/database-bridge`'s `ConnectionFactory`
and `RedisSimpleCache`) uses to compute which exact variable to read:

```{code-block} php
Config::scopedKey('REDIS_HOST');                        // 'REDIS_HOST'
Config::scopedKey('REDIS_HOST', 'cache2');              // 'REDIS_CACHE2_HOST'
Config::scopedKey('FILESYSTEM_S3_BUCKET', 'archive');   // 'FILESYSTEM_ARCHIVE_S3_BUCKET'
```

The segment always lands after the first underscore, so a key with a
longer prefix splits at that same point: `FILESYSTEM_S3_BUCKET` becomes
`FILESYSTEM_ARCHIVE_S3_BUCKET`, not `FILESYSTEM_S3_ARCHIVE_BUCKET`.

`$config->scopes(string $key): list<string>` is the inverse: every
connection name whose scoped form of `$key` is set, an empty value
included. `default` comes first when the plain key is set, then each
name, lowercased, in key order. Only names of an uppercase letter
followed by uppercase letters or digits match, so a key that merely
contains `$key`'s parts is not read as a connection:

```{code-block} php
// DB_CONNECTION=mysql, DB_REPORTING_CONNECTION=pgsql,
// DB_MAX_CONNECTIONS=8, FAILED_JOBS_DB_CONNECTION_NAME=reporting
$config->scopes('DB_CONNECTION');   // ['default', 'reporting']
```

`'default'` resolves to the plain, unprefixed key: a connection you
never name behaves exactly as if this feature did not exist. A scoped key
can coincide with a default one: a SQL connection named `app` would read
its database name from `DB_APP_NAME`, which is also the default
connection's Postgres application name. `kinetis/orm` refuses `app` as an
entity's connection, `kinetis/migrations` as a connection directory
or `--connection` value, and `kinetis/database-bridge` refuses
`DB_APP_CONNECTION` at boot, for that reason. `kinetis/orm` and
`kinetis/migrations` take connection names of lowercase ASCII letters and
digits starting with a letter, so no other two connection names share a
key.

Every package bootstrap except `kinetis/queue`'s and
`kinetis/database-bridge`'s reads its own selector unscoped
(`FILESYSTEM_DRIVER`, `MAILER_DSN`, `SEARCH_OPENSEARCH_HOST`,
`SEARCH_ELASTICSEARCH_HOST`, `SESSION_DRIVER`, `BROADCAST_DRIVER`) and
wires the default connection alone. `kinetis/queue`'s bootstrap wires the
one queue connection `QUEUE_CONNECTION_NAME` names, `default` when unset,
gated on that connection's own scoped `QUEUE_CONNECTION` selector;
`queue:work --connection=<name>` builds any other (see "Queue" below).
`kinetis/queue-failed-jobs` builds the one SQL connection
`FAILED_JOBS_DB_CONNECTION_NAME` names, `default` when unset (see
"Failed jobs" below).

`kinetis/database-bridge` binds every SQL connection whose
`DB_CONNECTION` or `DB_<NAME>_CONNECTION` is set, as `db.default` or
`db.<name>`. The default connection and every connection an ORM entity
names with `#[Entity(connection: ...)]` open while the application
boots; any other opens on its first `get()`. A `db.<name>` binding in
`bootstrap.php` replaces the bridge's before anything is built (see
{ref}`database-reference-registration`). Application code takes a named
connection by its id:

```{code-block} text
:caption: .env

DB_REPORTING_CONNECTION=pgsql
DB_REPORTING_HOST=reporting.internal
DB_REPORTING_NAME=reports
DB_REPORTING_USER=reports
DB_REPORTING_PASSWORD=secret
```

```{code-block} php
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\QueryBuilder\Query;

/** @var PostgresLink $reporting */
$reporting = $app->get('db.reporting');
$rows = new Query($reporting)->table('orders')->select('id', 'total')->get();
```

See {doc}`config`'s "Named connections" for the short version, and
{doc}`bootstrapping`'s "Binding an application service" for the ordinary,
non-database case.

## Overriding the default `Config` registration

`AppScope::boot()` registers `Config::fromEnvironment()` unless you've
already registered your own: useful for a test double, or a fully
computed configuration that doesn't come from the real environment at
all:

```{code-block} php
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;

$app = new AppScope();
$app->instance(Config::class, new Config(['DB_HOST' => 'test-db']));
$app->boot(); // your registration above is kept, not overwritten
```

This follows the same registration-before-boot discipline any other
`AppScope` service does (see {doc}`bootstrapping` for registering an
application service from `bootstrap.php`, and {doc}`container` for the
full registration-lock rule).

## `.env` loading mechanics

Every framework-owned entry point (`Kinetis\Runtime\HttpStartup`, the
whole of an application's `public/index.php`; `bin/kinetis`; and
`Kinetis\Testing\TestApplication`; see {doc}`testing`) calls
`Kinetis\Config\EnvFile::safeLoad($projectRoot)` unconditionally, before
`Kinetis\Runtime\AppEnvironment::detect()`. `APP_ENV` itself may be
defined for the first time in `.env` rather than already set in the real
process environment, so detection has to run after the load.

The load writes through `putenv()`, `$_ENV` and `$_SERVER`, which is what
puts a `.env` value in reach of the plain `getenv()` both
`Config::fromEnvironment()` and `AppEnvironment::detect()` read. See
{doc}`core-concepts` for where this sits in `HttpStartup`'s full boot
sequence.

## Config and the AOT cache

`Config` and `.env` sit outside the AOT compilation Kinetis builds for
production (see {doc}`caching`). That cache's value is being reproducible
from source alone: delete it, rebuild it, get back the identical
artifact. Environment variables break that: the process that ran
`bin/kinetis build` and the one serving requests later can legitimately
have different values injected into them. Baking `.env` into a compiled
cache file would mean a changed value did nothing until someone rebuilt
the cache.

## Every key in one place

Everything Kinetis and its packages read from the environment, grouped by
subsystem. Keys marked *scoped* follow the named-connection convention
above: `DB_HOST` becomes `DB_REPORTING_HOST` for a connection named
`reporting`. Application-defined keys (a `JWT_SECRET` your own bootstrap
reads via `Config::required()`, for instance) are yours to invent and are
not listed here.

The Default column uses three forms. A literal value, including
*(empty)* for a list, is what the key falls back to. An empty cell means
the key has no default; what leaving it out does is in the Purpose cell.
*(unset: …)* marks an activation gate: the package or subsystem stays
inert until the key is set, and the cell names what you get until then.
*(required for X)* is the opposite: once X is selected the key has no
default left, and reading it throws naming the key.

### Application (core)

| Key | Default | Purpose |
|---|---|---|
| `APP_ENV` | `production` | `development` (the exact name, ignoring case) selects live discovery; unset or any other name selects the AOT cache (see {doc}`caching`). |
| `OPENAPI_ENVIRONMENTS` | | Comma-separated `APP_ENV` values where `/openapi.json` and `/openapi` are served, matched ignoring case and surrounding space against the raw `APP_ENV` string (so a `staging` deployment can name itself). An absent `APP_ENV` matches `production`. Unset means neither path is reachable anywhere (see {doc}`routing-validation`). |
| `MAX_BODY_SIZE` | `2097152` | Request-body cap in bytes, enforced against declared `Content-Length` and actual bytes read (see {doc}`middleware`); must be positive. |
| `TRUSTED_PROXIES` | *(empty)* | Comma-separated addresses and CIDR ranges naming the deployment's own edge. Empty trusts no peer, and an entry that is neither an address nor a CIDR range is refused at startup. {doc}`runtime-adapters` owns the forwarded-header policy this configures. |

### Security headers (core)

Each key below carries its header's value verbatim, except the three
HSTS keys, which compose `Strict-Transport-Security` between them, and
the `{nonce}` placeholder in `SECURITY_CSP`. For the verbatim keys, an
empty value means unset (the header's default, or no header when it
has none), and the literal `off`, in any case, omits the header, so a
header with a built-in default can be switched off without sending an
invalid value. See {doc}`middleware`.

| Key | Default | Purpose |
|---|---|---|
| `SECURITY_FRAME_OPTIONS` | `DENY` | `X-Frame-Options` value. |
| `SECURITY_REFERRER_POLICY` | `strict-origin-when-cross-origin` | `Referrer-Policy` value. |
| `SECURITY_CSP` | | `Content-Security-Policy` value. Each literal `{nonce}` becomes the request's own nonce; see {doc}`middleware`'s "A nonce for inline scripts". |
| `SECURITY_PERMISSIONS_POLICY` | | `Permissions-Policy` value. |
| `SECURITY_HSTS_MAX_AGE` | | HSTS max-age in seconds. Unset means the header is not sent; an explicit `0` sends `max-age=0`, RFC 6797's withdrawal of a cached policy, and carries no directives; a negative value throws. |
| `SECURITY_HSTS_INCLUDE_SUBDOMAINS` | `true` | Appends `includeSubDomains` to a positive max-age. |
| `SECURITY_HSTS_PRELOAD` | `false` | Appends `preload` to a positive max-age. |
| `SECURITY_COOP` | | `Cross-Origin-Opener-Policy` value. |
| `SECURITY_CORP` | | `Cross-Origin-Resource-Policy` value. |
| `SECURITY_COEP` | | `Cross-Origin-Embedder-Policy` value. |

`X-Content-Type-Options: nosniff` is always sent and is not configurable.
A header already present on the response is never replaced, so one route
can set its own policy and keep it.

### Idempotency keys (core)

Read by `IdempotencyMiddleware` when a route registers it; each must be
a positive integer. See {doc}`middleware`'s "Idempotency keys".

| Key | Default | Purpose |
|---|---|---|
| `IDEMPOTENCY_TTL_SECONDS` | `86400` | How long a completed response is kept and replayed. |
| `IDEMPOTENCY_LOCK_SECONDS` | `60` | How long a request's lock on its key lasts; must exceed the longest handler. |
| `IDEMPOTENCY_MAX_RESPONSE_BYTES` | `1048576` | The largest response body stored for replay. |

### Discovery restriction

All optional; comma-separated sub-paths relative to each PSR-4 base
directory, for large applications that want a bounded scan (see
{doc}`cli`).

| Key | Restricts the scan for |
|---|---|
| `ROUTE_DISCOVERY_PATHS` | HTTP controllers (`#[Get]`/`#[Post]`/...) |
| `COMMAND_DISCOVERY_PATHS` | CLI commands (`#[Command]`) |
| `MCP_DISCOVERY_PATHS` | MCP tools and resources (`#[McpTool]`/`#[McpResource]`): read by `kinetis/mcp` |
| `MIDDLEWARE_DISCOVERY_PATHS` | Global middleware (`#[AsGlobalMiddleware]`) and middleware groups (`#[AsMiddlewareGroup]`) |
| `LISTENER_DISCOVERY_PATHS` | Event listeners (`#[Listener]`) |
| `BROADCAST_CHANNEL_DISCOVERY_PATHS` | Channel authorization callbacks (`#[BroadcastChannel]`): read by `kinetis/broadcasting` |

These are read through `getenv()` at discovery time rather than through
`Config`, so a `.env` value works and a `TestApplication` config override
does not.

### Database (`kinetis/database-bridge`): all scoped

Read by `kinetis/database-bridge`'s `ConnectionFactory`. The bridge's
package bootstrap binds one connection for every `DB_CONNECTION` and
`DB_<NAME>_CONNECTION` key that is set, a blank value included:
`db.default` for the plain keys, `db.<name>` (the name lowercased) for a
named one. `DB_DEFAULT_CONNECTION` names no connection, and
`DB_APP_CONNECTION` fails the boot (see [Named connections](#named-connections)).
`db.default` and every connection an ORM entity names open while the
application boots; any other opens on its first `get()`. Each
connection's `DB_CONNECTION` or `DB_<NAME>_CONNECTION` must be `mysql`
or `pgsql`, checked when the connection is built.

Only the plain `DB_CONNECTION` also binds the dialect contract its value
names (`MysqlLink` or `PostgresLink`) and `SqlLink`, both resolving
`db.default`. The bootstrap checks that value when it registers, so
`DB_CONNECTION=` fails the boot; without `DB_CONNECTION`, nothing binds those contracts. An
entity on a connection with no `db.<name>` binding, from the bridge or
`bootstrap.php`, fails with `DatabaseNotConfiguredException` when the
ORM is first used.

| Key | Default | Purpose |
|---|---|---|
| `DB_CONNECTION` | *(unset: no database)* | `mysql` or `pgsql`. |
| `DB_HOST` | `127.0.0.1` | Server host. |
| `DB_PORT` | `3306` / `5432` | Per dialect; must be a valid TCP port (1 to 65535). |
| `DB_NAME` | `app` | Database name. |
| `DB_USER` | `app` | User. |
| `DB_PASSWORD` | *(required for mysql/pgsql)* | Password. An empty value is a valid empty password, not a missing key. |
| `DB_DRIVER` | `auto` | `auto` (native when `KINETIS_RUNTIME=resident-event-loop`, which the Kinetis HTTP server's and the AMPHP runtime's entrypoints set, `frankenphp_handle_request()` exists, or `RR_MODE=http` is set, PDO everywhere else: Lambda included), `native`, or `pdo`. |
| `DB_CHARSET` | `utf8mb4` on MySQL | Connection charset; identifier characters only. |
| `DB_COLLATION` | | MySQL collation (`SET NAMES ... COLLATE`); identifier characters only. Rejected by the Postgres drivers. |
| `DB_SSLMODE` | | `disable`/`require`/`verify-ca`/`verify-full` on every driver; libpq additionally accepts `allow`/`prefer`, which the MySQL drivers reject as having no opportunistic TLS. |
| `DB_SSL_CA` | | CA bundle path for the verify modes. |
| `DB_SSL_CERT` | | Client certificate for mutual TLS; requires `DB_SSL_KEY` and a TLS `DB_SSLMODE`. |
| `DB_SSL_KEY` | | Client private key; requires `DB_SSL_CERT`. Postgres requires `0600` permissions. |
| `DB_CONNECT_TIMEOUT` | | Seconds; must be a positive integer. Bounds connecting only; no statement timeout exists. Unset leaves the driver's default, 30 seconds on PDO PostgreSQL. |
| `DB_APP_NAME` | | Postgres `application_name`. Rejected by the MySQL drivers. |
| `DB_COMPRESSION` | | MySQL protocol compression. On for `1`/`true`/`on`/`yes` (case-insensitively); any other value is off. Rejected by the Postgres drivers. |
| `DB_MAX_CONNECTIONS` | `8` | Async drivers' pool width; must be at least 1, per server process under the Kinetis HTTP server and the AMPHP runtime, where `APP_CORES` is the process count, per worker thread under FrankenPHP, per worker process under RoadRunner (see {doc}`performance-tuning`). |
| `DB_WARM_CONNECTIONS` | `0`; `DB_MAX_CONNECTIONS` when `KINETIS_RUNTIME=resident-event-loop`, which the Kinetis HTTP server and the AMPHP runtime set | Connections opened when the link is built instead of on first use: load-bearing for the mysqli driver under worker mode; must not be negative. |
| `DB_READ_HOSTS` | *(unset: no replicas)* | Comma-separated read-replica hosts. Each replica takes every other key from its connection; an empty value is unset. A blank, repeated or `DB_HOST` entry fails the boot. Safe HTTP requests read from a replica (see {ref}`read replicas <read-replicas>`). |
| `DB_READ_FALLBACK` | `primary` | What a down replica costs a read: `primary` runs it on the primary, `fail` fails it and adds a readiness check per replica. Any other value fails the boot. |

### Redis (`kinetis/cache-redis`, `kinetis/queue-redis`): all scoped

`REDIS_CLUSTER`, `REDIS_URL` and `REDIS_HOST` are checked in that order,
and the first one set decides how the connection is addressed:
`REDIS_CLUSTER=true` selects the cluster client, otherwise `REDIS_URL`
wins over `REDIS_HOST`. A `REDIS_URL` carrying a password or a database
index wins over `REDIS_PASSWORD` and `REDIS_DATABASE` too. With none of
the three set, Redis is off (see {doc}`persistence` for what
`CacheInterface` binds to then).

| Key | Default | Purpose |
|---|---|---|
| `REDIS_CLUSTER` | `false` | Use Redis Cluster mode. Supported by the cache; `kinetis/queue-redis` supports standalone Redis only and rejects `true`. |
| `REDIS_CLUSTER_SEEDS` | *(required for cluster)* | Comma-separated seed nodes for Cluster bootstrap: `host:port`, or `[ipv6-address]:port` for an IPv6 node. |
| `REDIS_URL` | | Full `redis://` URI. |
| `REDIS_HOST` | | Server host. |
| `REDIS_PORT` | `6379` | Port; must be a valid TCP port (1 to 65535). |
| `REDIS_PASSWORD` | | Password. |
| `REDIS_DATABASE` | `0` | Database index (single-node only; Cluster has no `SELECT`); must not be negative. |
| `REDIS_TIMEOUT` | `5` | Operation budget, seconds: connect, reply, and cluster redirects together; must be positive. |
| `REDIS_TLS` | `false` | Connect over TLS. |
| `REDIS_TLS_VERIFY_PEER` | `true` | Verify the server certificate, discovered and redirected cluster nodes included. |
| `REDIS_TLS_CA_FILE` | | CA certificate for verification. |
| `REDIS_CACHE_NAMESPACE` | `default` | Key namespace the cache owns; letters, digits, underscores and dashes. |

### Queue (`kinetis/queue` + backend packages)

Read by `kinetis queue:work` and `kinetis/queue`'s package bootstrap.
Each queue connection has its own backend selector
(`QUEUE_CONNECTION` for `default`, `QUEUE_<NAME>_CONNECTION` for a named
one, with no fallback between them) and the backend-specific keys below
are scoped by the same name: `QUEUE_REPORTS_CONNECTION=sqs` reads
`QUEUE_REPORTS_SQS_REGION`. The bootstrap binds the connection
`QUEUE_CONNECTION_NAME` names; `queue:work --connection=<name>` runs any
connection. {doc}`appendix-queue`'s "Named connections" is the
contract. Setting the bound connection's selector does two things
beyond selecting a backend. It decides which capabilities the bound
backend has beyond `QueueInterface`: `redis`, `sql`, and `rabbitmq` can
clear a queue and `sqs` cannot, so `kinetis queue:clear` refuses on an
`sqs` connection, see {doc}`queue`'s "Clearing is a separate
capability". And it is what makes a listener marked
`Kinetis\Events\ShouldQueue` actually queue: the bootstrap binds
`ListenerInvokerInterface` to the queued invoker, where leaving that
selector unset leaves core's inline default in place (see {doc}`events`).

| Key | Default | Purpose |
|---|---|---|
| `QUEUE_CONNECTION` | *(unset: no queue)* | The `default` connection's backend: `redis` (needs `kinetis/queue-redis`), `sql` (needs `kinetis/queue-sql`), `sqs` (needs `kinetis/queue-sqs`), or `rabbitmq` (needs `kinetis/queue-rabbitmq`). A named connection reads `QUEUE_<NAME>_CONNECTION` instead. The bootstrap gates on the bound connection's selector being absent, not blank. |
| `QUEUE_CONNECTION_NAME` | `default` | The connection the bootstrap binds to `QueueInterface`. `queue:work --connection=<name>` ignores it. |
| `QUEUE_MAX_ATTEMPTS` | `0` | Worker-level default attempts cap (`0` = no retries, and must not be negative); a job's own `push(maxAttempts: ...)` wins. Bounds the attempt count only; `QUEUE_RETRY_BASE_DELAY_SECONDS` sets how long each retry waits (see {doc}`queue`). |
| `QUEUE_RETRY_BASE_DELAY_SECONDS` | `5` | Seconds the first retry of a failed job waits, doubling per attempt up to a fixed 15-minute ceiling: `min(900, base * 2 ** (attempt - 1))`. Admitted range `0` to `900`; `0` selects immediate retries. The backend holds the job: the worker never sleeps (see {doc}`queue`). |
| `QUEUE_POLL_TIMEOUT` | `5` | Seconds `queue:work` waits per poll; must be a positive integer, since a persistent worker needs a bounded wait to periodically check for a shutdown signal. |
| `QUEUE_VISIBILITY_TIMEOUT_SECONDS` | `300` | `kinetis/queue-redis`, `kinetis/queue-sql` and `kinetis/queue-sqs`: reclaim a crashed worker's reserved job after this long. The worker renews a running job's reservation at half this window, so it sizes crash recovery rather than job duration. Redis and SQL need a positive integer; SQS admits `1` to `43200` and sends the value on every `ReceiveMessage`, overriding the queue's own `VisibilityTimeout` attribute (see {doc}`queue`). |
| `QUEUE_SQS_REGION` | *(required for sqs)* | AWS region. |
| `QUEUE_SQS_ENDPOINT` | | SQS-compatible endpoint (LocalStack). One origin (scheme, host, optional port) and nothing else; unset leaves AsyncAws its regional table and refuses an ambient `AWS_ENDPOINT_URL`. |
| `QUEUE_SQS_PLAINTEXT` | `false` | Allows an `http://` value for `QUEUE_SQS_ENDPOINT`. |
| `QUEUE_SQS_TIMEOUT` | `30` | Seconds bounding each SQS request and each credential lookup; must be positive, and set above the longest long poll the application issues (at most a five-second slice). |
| `QUEUE_SQS_QUEUE_PREFIX` | | Queue-name prefix for shared AWS accounts. |
| `QUEUE_RABBITMQ_URL` | *(required for rabbitmq)* | `amqp://` URI. |
| `QUEUE_RABBITMQ_QUEUE_PREFIX` | | Queue-name prefix. |

AWS credentials for SQS are never read from `Config`: the client uses
AWS's own default credential provider chain.

### Failed jobs (`kinetis/queue-failed-jobs`)

Read when the failed-job store is first resolved, by `queue:work`
before it prints that it started, and by the `queue:failed`,
`queue:retry`, `queue:forget` and `queue:prune` commands. Installing the
package turns recording on; there is no on/off key.

| Key | Default | Purpose |
|---|---|---|
| `FAILED_JOBS_DB_CONNECTION_NAME` | `default` | The database connection the store uses: the `DB_*` keys for `default`, which an unset or blank value selects, and `DB_{NAME}_*` for any other name (see "Database" above). Validated against the connection-name grammar before the link is built. `DB_*_CONNECTION` is that connection's dialect, hence the `_CONNECTION_NAME` suffix. |

### Workflows (`kinetis/workflow`)

Read when `Workflows` or the engine is first resolved: by a request
starting a run, by `queue:work` running `ExecuteWorkflow`, and by the
`workflow:recover` and `workflow:prune` commands ({doc}`workflows`).

| Key | Default | Purpose |
|---|---|---|
| `WORKFLOW_DB_CONNECTION_NAME` | `default` | The database connection holding the workflow tables: the `DB_*` keys for `default`, which an unset or blank value selects, and `DB_{NAME}_*` for any other name (see "Database" above). Validated against the connection-name grammar. |
| `WORKFLOW_QUEUE` | `default` | The queue name continuation jobs are pushed to on the bound queue. |
| `WORKFLOW_LEASE_SECONDS` | `300` | How long a worker holds a run between two recorded calls. Keep it above the longest step. At least 1. |

Step retries wait the queue worker's schedule over
`QUEUE_RETRY_BASE_DELAY_SECONDS` (see the queue keys above).

### Migrations (`kinetis/migrations`)

Read by the `migrate*` commands, which connect through the same `DB_*`
keys as `kinetis/database-bridge`: the default block for the files in
`migrations/`, and `DB_{NAME}_*` for each connection directory
`migrations/<name>/` ({doc}`migrations`).

| Key | Default | Purpose |
|---|---|---|
| `MIGRATE_CONNECTION_NAME` | | When non-empty, narrows `migrate`, `migrate:status` and `migrate:rollback` to that one connection (`default` included); the `--connection=<name>` flag wins over it. Unset or empty, `migrate` and `migrate:status` cover every connection, and `migrate:rollback` needs `--connection=<name>` once connection directories exist. |

### File storage (`kinetis/storage` + `kinetis/storage-s3`)

The gate below is on the unscoped key: installing `kinetis/storage` alone
registers nothing, and `FilesystemOperator` binds only once
`FILESYSTEM_DRIVER` is set. `FilesystemFactory::fromConfig()`, called
directly, bypasses that gate: it reads the key scoped and falls back to
`local`. Every other key here is scoped.

| Key | Default | Purpose |
|---|---|---|
| `FILESYSTEM_DRIVER` | *(unset: no filesystem)* | `local`, or `s3` (needs `kinetis/storage-s3`). |
| `FILESYSTEM_ROOT` | *(required for local)* | Local disk root path. Must be non-empty; `/` is valid. |
| `FILESYSTEM_S3_BUCKET` | *(required for s3)* | Bucket name. |
| `FILESYSTEM_S3_REGION` | *(required for s3)* | AWS region. |
| `FILESYSTEM_S3_PREFIX` | | Key prefix. |
| `FILESYSTEM_S3_ENDPOINT` | | S3-compatible endpoint (MinIO): one origin, addressed path-style. |
| `FILESYSTEM_S3_PLAINTEXT` | `false` | Allow an `http://` endpoint. |
| `FILESYSTEM_S3_TIMEOUT` | `60` | Seconds per S3 request: connect, idle and transfer. Must be positive. |
| `FILESYSTEM_S3_ACCESS_KEY_ID` | | Static access key used for this connection instead of the AWS credential chain. Set together with `FILESYSTEM_S3_SECRET_ACCESS_KEY`; one alone is refused. |
| `FILESYSTEM_S3_SECRET_ACCESS_KEY` | | Secret for `FILESYSTEM_S3_ACCESS_KEY_ID`. |

### Mail (`kinetis/mailer`): scoped

The gate below is on the unscoped `MAILER_DSN`; both keys are scoped when
`MailerFactory::fromConfig()` is called for a named connection.

| Key | Default | Purpose |
|---|---|---|
| `MAILER_DSN` | *(unset: no mailer)* | Symfony Mailer transport DSN (`smtp://...`, `sendgrid+api://...`, ...). |
| `MAILER_TIMEOUT` | `30` | Seconds per API send: idle and total. Must be positive. SMTP ignores it; Symfony instead inherits PHP's per-operation `default_socket_timeout`, which is not a total-send deadline. |

### Webhooks (`kinetis/webhooks`)

| Key | Default | Purpose |
|---|---|---|
| `WEBHOOKS_TIMEOUT_SECONDS` | `15` | The budget for one outbound delivery attempt, in seconds; must be positive. A non-positive value fails at worker boot. |
| `WEBHOOKS_ALLOW_PRIVATE_NETWORKS` | `false` | Admits `http` endpoint URLs and internal addresses past the SSRF guard. Development and tests only. See {doc}`webhooks`. |

### Encryption (`kinetis/encryption`)

| Key | Default | Purpose |
|---|---|---|
| `ENCRYPTION_KEY` | *(unset: no encrypter)* | 32 bytes in base64url without padding, as `encryption:key` prints. Encrypts and decrypts. A malformed value fails at boot. |
| `ENCRYPTION_PREVIOUS_KEYS` | | Comma-separated older keys in the same encoding; decrypt only, tried in order after `ENCRYPTION_KEY`. An empty or malformed entry, or any value without `ENCRYPTION_KEY`, fails at boot. See {doc}`encryption`. |

### Search (`kinetis/search-opensearch`, `kinetis/search-elasticsearch`): scoped

Both engine packages read the same keys under their own prefix:
`SEARCH_OPENSEARCH_` or `SEARCH_ELASTICSEARCH_`, written `SEARCH_..._`
below. The gate is on the unscoped `..._HOST`; every key is scoped when
the engine's `fromConfig()` is called for a named connection.

| Key | Default | Purpose |
|---|---|---|
| `SEARCH_..._HOST` | *(unset: no client)* | One `http(s)://host[:port]` origin. No userinfo, path, query or fragment. |
| `SEARCH_..._PLAINTEXT` | `false` | Accept an `http` origin. |
| `SEARCH_..._TIMEOUT` | `30` | Seconds per request: idle and total. Must be positive. |
| `SEARCH_..._MAX_RESPONSE_BYTES` | `8388608` | Largest response body accepted. Must be positive. |
| `SEARCH_..._USERNAME` | | Basic-auth user. |
| `SEARCH_..._PASSWORD` | | Basic-auth password. |
| `SEARCH_..._VERIFY_PEER` | `true` | Verify the server certificate. |
| `SEARCH_ELASTICSEARCH_API_KEY` | | Elasticsearch only: an API key, instead of a username and password. |
| `SEARCH_ELASTICSEARCH_API_KEY_ID` | | Elasticsearch only: the key's id, when it is held separately from its secret. |

### Sessions (`kinetis/session`)

| Key | Default | Purpose |
|---|---|---|
| `SESSION_DRIVER` | *(unset: no store)* | `file`, `redis`, or `sql`. Any other value throws at boot. |
| `SESSION_LIFETIME` | `7200` | Seconds a session stays readable from its last write; must be positive. Every write refreshes the browser cookie's `Max-Age` alongside the backend's own storage TTL, so the two never drift apart. |
| `SESSION_COOKIE` | `kinetis_session` | Cookie name. A `__Host-`/`__Secure-` prefix requires `SESSION_SECURE`. |
| `SESSION_SAMESITE` | `Lax` | Cookie `SameSite` attribute: `Strict`, `Lax`, or `None`. `None` requires `SESSION_SECURE`. |
| `SESSION_SECURE` | `true` | Cookie `Secure` attribute: `false` only for non-TLS local development. |
| `SESSION_FILES_DIR` | `<system temp>/kinetis-sessions` | The `file` driver's directory. |
| `SESSION_DB_CONNECTION` | `default` | The `sql` driver's connection, bound as `db.<name>` (see {doc}`session`). |
| `SESSION_AUTH_LIFETIME` | `43200` | Seconds a `Session::signIn()` stays valid, read by `SessionAuthMiddleware`; must be a positive integer, checked when the middleware is constructed. |

The `redis` and `sql` drivers each need their own package installed and
configured, and say which when they are not; {doc}`session` lists what
each one requires.

### Passkeys (`kinetis/passkeys`)

Read once at boot; without `PASSKEY_RP_ID` the package is inert, and any
other invalid value fails the boot. See {doc}`passkeys`.

| Key | Default | Purpose |
|---|---|---|
| `PASSKEY_RP_ID` | *(unset: no passkeys)* | The relying party ID: a lowercase host name with no scheme or port. |
| `PASSKEY_RP_NAME` | the RP ID | The name sent as `rp.name` in registration options. |
| `PASSKEY_ORIGINS` | *(required with an RP ID)* | Comma-separated exact `scheme://host[:port]` origins on the RP ID or its subdomains; `https`, or `http://localhost:<port>` when the RP ID is `localhost`. |
| `PASSKEY_CHALLENGE_TTL` | `300` | Seconds an options response can be answered; must be a positive integer. |
| `PASSKEY_DB_CONNECTION` | `default` | The connection holding `kinetis_passkeys`, bound as `db.<name>`. |

### MCP (`kinetis/mcp`)

`MCP_DISCOVERY_PATHS`, in the discovery table above, also belongs to this
package.

| Key | Default | Purpose |
|---|---|---|
| `MCP_ALLOWED_ORIGINS` | *(empty)* | Comma-separated exact `Origin` values allowed on `/mcp`, trimmed. Empty rejects with `403` any request that sends an `Origin` header at all; requests without one (CLI clients, server-to-server) always pass. |
| `MCP_HTTP_PUBLIC` | `false` | Serves `/mcp` to unauthenticated callers. Left at `false`, a request no `mcp`-group middleware registered a `CurrentUserInterface` for is answered `401` before anything is dispatched (see {doc}`mcp`'s "Securing the HTTP transport"). |
| `MCP_STATE_KEY` | *(unset)* | The HMAC-SHA256 key that signs the `requestState` of a tool asking the user for input (see {doc}`mcp`'s "Ask the user"). Required only by tools that call `Elicitation::elicit()`, and at least 32 bytes; generate one with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` and keep it secret. Unset or shorter, no state is issued or accepted: such a call fails with `-32603 Internal error.`, and the reason is logged. Changing the key invalidates every state already issued: a retry carrying one is refused with `-32602`, and the client starts the call again. |
| `MCP_TASK_TTL_SECONDS` | `86400` | Read by `kinetis/mcp-tasks`: how long a task lives after its last update (see {doc}`mcp-tasks`). An expired task reads as no task, and `mcp-tasks:prune` deletes it. At least 1. |

### Internationalisation (`kinetis/i18n`)

| Key | Default | Purpose |
|---|---|---|
| `APP_LOCALE` | `en` | The default locale and the last fallback for a missing message. A BCP 47 language with an optional script and region, such as `pt-BR` or `zh-Hans`. |
| `APP_LOCALES` | `APP_LOCALE` | Comma-separated locales `Accept-Language` negotiation may select. It must include `APP_LOCALE`, or startup fails. See {doc}`i18n`. |

### Kinetis HTTP server (`kinetis/http-server`)

The shared `APP_*` server settings belong to `kinetis/process-supervisor`'s
`ServerConfig`, which both the Kinetis HTTP server and the AMPHP runtime
read. Only `kinetis/http-server` uses `APP_KEEPALIVE_TIMEOUT` and
`APP_WRITE_TIMEOUT`, and it reads its own `APP_STATIC_ROOT` and
`APP_STATIC_CACHE_CONTROL`. {doc}`kinetis-http-server` owns the settings table
and their defaults; {doc}`amphp-runtime` covers the AMPHP runtime.

### Telemetry (`kinetis/telemetry`)

| Key | Default | Purpose |
|---|---|---|
| `OTEL_EXPORTER_OTLP_ENDPOINT` | *(unset: tracing off)* | Collector's OTLP/HTTP base URL. Without it the provider is a no-op, so telemetry is opt-in per environment rather than per install. |
| `OTEL_SERVICE_NAME` | `kinetis` | The `service.name` resource attribute. |
| `OTEL_EXPORTER_OTLP_HEADERS` | | Export-request headers, `key=value,key2=value2`, where a hosted backend's auth goes. |
| `OTEL_TRACES_SAMPLER` | `parentbased_always_on` | Exactly one of `always_on`, `always_off`, `traceidratio`, `parentbased_always_on`, `parentbased_always_off`, `parentbased_traceidratio`. Any other name throws. |
| `OTEL_TRACES_SAMPLER_ARG` | `1.0` | Sampling ratio for the two `traceidratio` samplers; must be between 0 and 1. |

### Broadcasting (`kinetis/broadcasting`)

`BROADCAST_DRIVER` and `BROADCAST_ALLOWED_ORIGINS` are read unscoped. The
driver keys are scoped, and the package bootstrap builds only the default
connection.

| Key | Default | Purpose |
|---|---|---|
| `BROADCAST_DRIVER` | `null` | `null` (`NullBroadcaster`, a silent no-op), `pusher` (the wire protocol Soketi, Laravel Reverb, and Pusher's hosted service share), `mercure`, or `centrifugo`. Any other value throws at boot. |
| `BROADCAST_APP_ID` | *(required for pusher)* | App ID. |
| `BROADCAST_KEY` | *(required for pusher)* | App key: also the value a browser client subscribes with. |
| `BROADCAST_SECRET` | *(required for pusher)* | App secret, used to sign trigger requests and private/presence channel authorizations. |
| `BROADCAST_HOST` | `api.pusherapp.com` | Server host the backend publishes to. |
| `BROADCAST_PORT` | `443` | Server port; must be a valid TCP port (1 to 65535). |
| `BROADCAST_TLS` | `true` | Connect over TLS. |
| `BROADCAST_MERCURE_URL` | *(required for mercure)* | Hub URL the backend publishes to; the publisher token's audience. |
| `BROADCAST_MERCURE_PUBLIC_URL` | `BROADCAST_MERCURE_URL` | Hub URL browsers open; the subscriber token's audience. |
| `BROADCAST_MERCURE_JWT_SECRET` | *(required for mercure)* | HS256 key shared with the hub for both roles; at least 32 bytes. |
| `BROADCAST_MERCURE_JWT_ISSUER` | *(required for mercure)* | The tokens' `iss`, the hub's trusted issuer. |
| `BROADCAST_MERCURE_COOKIE_NAME` | `__Secure-mercure_access_token` | Subscriber cookie name, matching the hub's; an RFC 6265 token. An unprefixed name serves plain-HTTP development. |
| `BROADCAST_MERCURE_TOKEN_TTL` | `300` | Seconds a subscriber token and its cookie live; above zero. |
| `BROADCAST_CENTRIFUGO_URL` | *(required for centrifugo)* | Server API base URL the backend publishes to. |
| `BROADCAST_CENTRIFUGO_API_KEY` | *(required for centrifugo)* | Server API key, sent as `X-API-Key`. |
| `BROADCAST_CENTRIFUGO_TOKEN_SECRET` | *(required for centrifugo)* | HS256 key for connection and subscription tokens; at least 32 bytes. |
| `BROADCAST_CENTRIFUGO_TOKEN_TTL` | `300` | Seconds a connection or subscription token lives; above zero. |
| `BROADCAST_TIMEOUT` | `30.0` | The whole budget for one publish request, for every driver, in seconds; must be above zero. A non-positive value fails at worker boot and names the scoped key. Each driver's `fromConfig()` applies it even to an injected `Http`. |
| `BROADCAST_ALLOWED_ORIGINS` | *(empty)* | Comma-separated exact `Origin` values the broadcasting routes' own guard admits on `POST /broadcasting/auth` and `POST /broadcasting/connection-token`, on top of the request's own origin, which always passes. Requests without an `Origin` header (server-side clients) pass too; any other origin is `403`. Not a CORS policy: a cross-origin browser request must also be allowed by the global `CorsMiddleware`. Not connection-scoped: the routes are one pair. See {doc}`broadcasting`'s "Securing the endpoint". |

The keys above address the server your *backend* publishes to. Where the
hub is reachable from a *browser* is a separate address: for Mercure it
is `BROADCAST_MERCURE_PUBLIC_URL`, which only sets the subscriber token's
audience; for Pusher-protocol servers and Centrifugo no
`kinetis/broadcasting` key holds it: the application owns that value
and hands it to its own client code. The `pingpong` example reads it from
its own `BROADCAST_BROWSER_HOST`/`BROADCAST_BROWSER_PORT` keys through
`Config`, the same way any application-defined key works. See
{doc}`broadcasting`.

## See also

- {doc}`config`: the task-first guide to `.env` loading, typed `Config`
  access, and named connections.
- {doc}`bootstrapping`: registering an application service or global
  middleware from `bootstrap.php`.
- {doc}`container`: `AppScope`'s registration-lock discipline, and how
  `RequestScope` delegates to a `Config` it never explicitly registered
  itself.
- {doc}`caching`: the AOT cache's reproducible-from-source invariant.
- {doc}`appendix`: the `Kinetis\Config` namespace in the full system map.
