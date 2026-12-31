# Redis

`kinetis/cache-redis` binds `Psr\SimpleCache\CacheInterface` to Redis
from `REDIS_*` configuration, which is how a Kinetis application normally
uses Redis. The `kinetis/redis` transport underneath it also serves
{doc}`queue-redis` and the Redis session store. {doc}`appendix-redis`
holds the full transport and cache contract.

This cache is a runtime key-value store, unrelated to {doc}`caching`'s
build-time compilation beyond the shared word.

## A cache in a Kinetis application

```{code-block} sh
composer require kinetis/cache-redis
```

```{code-block} text
:caption: .env

REDIS_HOST=cache.internal
REDIS_PORT=6379
REDIS_PASSWORD=secret
```

With Redis configured, `AppScope::boot()` binds `CacheInterface` to
`Kinetis\SimpleCache\RedisSimpleCache`, and any class injects it. To
cache an expensive read, inject `Kinetis\SimpleCache\CacheCoordinator`
and let `remember()` compute a missing value:

```{code-block} php
use Kinetis\SimpleCache\CacheCoordinator;

final readonly class ArticleSummaries
{
    public function __construct(private CacheCoordinator $cache) {}

    /** @param callable(int): array<string, mixed> $load */
    public function get(int $id, callable $load): array
    {
        return $this->cache->remember(
            "article.summary.{$id}",
            300,
            static fn (): array => $load($id),
        );
    }
}
```

When the key has expired, one caller computes it and the rest read
what it stored, instead of every concurrent request recomputing it
({ref}`redis-remember`).

- **Configuration.** `REDIS_URL` (`redis://:password@host:6379/0`) wins
  outright over `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` and
  `REDIS_DATABASE`. `REDIS_TIMEOUT` (default 5 seconds) is the budget for
  a whole operation, connecting and cluster redirects included, not a
  connect timeout. {doc}`config` lists every key.
- **Without Redis.** With none of `REDIS_URL`, `REDIS_HOST` and
  `REDIS_CLUSTER` set, `CacheInterface` is `NullSimpleCache`, which
  always misses and never stores. `RateLimitMiddleware` and
  `IdempotencyMiddleware` (see {doc}`middleware`) and
  `kinetis/auth-jwt`'s `RevocationStore` (see
  {doc}`auth-jwt`) refuse it at construction, since a cache that stores
  nothing enforces nothing.
- **Redis configured, package missing.** The binding is a cache whose
  every operation throws `SimpleCacheUnavailableException` naming
  `kinetis/cache-redis`. The application still boots, so a leftover
  `REDIS_*` key is not fatal, and code that uses the cache fails loudly
  instead of silently missing.
- **Values and keys.** Any serializable PHP value can be stored. Each key
  is stored as `kinetis_cache:<namespace>:<key>`, where the namespace is
  `REDIS_CACHE_NAMESPACE` (letters, digits, underscores and dashes;
  `default` unless set). A failure names the operation, never the key, so
  a key holding a session identifier or token hash stays out of logs and
  error pages. A value the serializer cannot encode, and a stored value
  it cannot decode, are failures like any other: they raise
  `CacheException` rather than returning a miss or the default, and
  `get()` leaves the entry where it is.
- **Several keys.** Prefer `getMultiple()` and `deleteMultiple()` to a
  loop of single calls ({ref}`redis-reference-batching`).
- **`clear()`** deletes this namespace's keys and nothing else, by
  scanning every node's keyspace. It is neither atomic nor a snapshot:
  use it to reset a cache, not inside request handling.

```{warning}
A failed cache call throws `Kinetis\SimpleCache\Exception\CacheException`.
When its previous exception is `Kinetis\Redis\Exception\OutcomeUnknown`,
the command was sent and no reply came back, so a `set()` or `delete()`
may have been applied. The command is never sent again; repeat it only
when applying it twice is harmless.
```

A cache on named `REDIS_*` keys instead of the default ones is
{ref}`redis-reference-named-cache`.

The cache `AppScope::boot()` binds closes its connection when the
application scope is disposed. A cache the application builds and binds
itself registers `$app->onDispose($cache->dispose(...))`; see
{ref}`redis-reference-cache-ownership`.

(redis-remember)=
## Computing a value once

`CacheCoordinator::remember(string $key, null|int|DateInterval $ttl,
callable $compute)` returns the cached value, or calls `$compute`,
stores its result for `$ttl` and returns it. A cached `null` is a hit.
`AppScope::boot()` registers one shared instance; inject it rather than
constructing one.

- **In one worker.** The first caller to miss a key computes it, and
  other Fibers missing the same key wait for it to finish, then read the
  cache themselves. They never receive the first caller's value object
  or exception.
- **Across workers.** On a cache with locks (`RedisSimpleCache`), the
  computing caller also takes a 10-second lock, so another worker that
  misses waits for the stored value instead of computing it, polling
  every 50 to 150 ms. After 10 seconds without a value it computes
  anyway: serving the request wins over computing only once. A
  `$compute` that takes longer than that is computed again by every
  waiting worker; run such work under `lock()` instead.
- **Failures.** An exception from `$compute` propagates and nothing is
  stored, so the next caller computes again. A value the cache fails to
  store is logged at warning level and still returned. Either way the
  holder releases its lock, and a waiting worker takes it on its next
  poll and computes the value itself. When the cache read or the lock
  acquisition itself fails, `remember()` throws the cache's
  `Psr\SimpleCache\CacheException`.
- **Other caches.** A cache without locks keeps the one-worker sharing
  only. `NullSimpleCache` stores nothing, so `remember()` calls
  `$compute` every time.

(redis-locks)=
## Locks

`CacheCoordinator::lock(string $name, int $ttlSeconds, callable
$callback, float $waitSeconds = 0.0)` runs `$callback` while holding the
lock `$name` and returns its result, so only one worker runs the job at
a time:

```{code-block} php
use Kinetis\SimpleCache\CacheCoordinator;
use Kinetis\SimpleCache\Exception\LockTimeoutException;

try {
    $coordinator->lock('reports.nightly', 600, fn (): int => $reports->rebuild(), waitSeconds: 5.0);
} catch (LockTimeoutException) {
    // Another worker is rebuilding the reports.
}
```

- **Waiting.** A held lock is retried every 50 to 150 ms until
  `$waitSeconds` pass, then `Kinetis\SimpleCache\Exception\LockTimeoutException`
  is thrown and `$callback` never runs. The default, `0.0`, tries once.
  Waits suspend through the event loop, so other requests keep running.
- **Expiry.** The lock is advisory and expires after `$ttlSeconds`
  whether or not `$callback` has finished; it is never renewed. Choose a
  TTL longer than the work. If the lock expired before `$callback`
  returned, the release finds another holder's token, leaves that lock
  in place, and logs a warning naming the lock; the callback's result or
  exception is unchanged.
- **Failures.** A cache failure while acquiring throws `CacheException`.
  An acquisition whose reply was lost counts as not acquired and is
  never sent again; its TTL frees the lock.
- **Caches without locks.** On `NullSimpleCache`, or any cache that does
  not implement `Kinetis\SimpleCache\AtomicLockInterface`, `lock()`
  throws `SimpleCacheUnavailableException` when it is called. With Redis
  configured but `kinetis/cache-redis` missing, it throws the exception
  naming the package.
- **Names.** A lock name follows the cache's key rules; it is stored as
  the cache key `lock.<name>`.

## TLS

Add `REDIS_TLS=true` to a single-node or cluster connection:

```{code-block} text
REDIS_HOST=cache.example.com
REDIS_PORT=6380
REDIS_TLS=true
REDIS_TLS_CA_FILE=/etc/ssl/certs/redis-ca.crt
```

`REDIS_TLS_CA_FILE` points at a CA certificate to verify the server
against; omit it to use the system's default trust store.
`REDIS_TLS_VERIFY_PEER=false` skips verification entirely: useful
against a self-signed certificate in development, not in production.

## Redis Cluster

Set `REDIS_CLUSTER=true` and `REDIS_CLUSTER_SEEDS` instead of
`REDIS_HOST` or `REDIS_URL`:

```{code-block} text
REDIS_CLUSTER=true
REDIS_CLUSTER_SEEDS=10.0.0.1:6379,10.0.0.2:6379,10.0.0.3:6379
REDIS_PASSWORD=secret
```

Several seeds let the client discover the cluster's layout while one
seed is down. Every key is routed to the node that owns it, and
`REDIS_PASSWORD` and `REDIS_TLS` apply to every node. Redis Cluster
serves database 0 only, so there is no `REDIS_DATABASE`.
`kinetis/queue-redis` supports standalone Redis only, so it rejects its
connection's `REDIS_CLUSTER=true` (see {doc}`queue-redis`).

A seed is `host:port`, or `[address]:port` for an IPv6 node:

```{code-block} text
REDIS_CLUSTER_SEEDS=[2001:db8::10]:6379,[2001:db8::11]:6379
```

An unbracketed IPv6 address (`2001:db8::10:6379`) is rejected rather than
guessed at, since its own colons make the port ambiguous. A malformed
seed, an empty entry, or a port outside 1-65535 fails when the cache is
configured, before any connection is attempted. Application code works
against `CacheInterface` either way.

```{warning}
A cluster announces its nodes, in `CLUSTER SLOTS` and in `MOVED`/`ASK`
redirects, by IP address unless it is configured with
`cluster-announce-hostname` and `cluster-preferred-endpoint-type
hostname`. With peer verification on, a certificate carrying only
hostname SANs verifies against the seed and fails against every
discovered node. Give the certificates IP SANs or announce hostnames on
the server; verification is never relaxed for a discovered node.
```

## Raw Redis commands

`CacheInterface` covers caching. For any other command, bind a
`kinetis/redis` client yourself: {ref}`redis-reference-client` shows the
wiring and what each failure means, and the
[`kinetis/redis` README](https://github.com/kinetis-dev/redis#readme)
covers standalone use. {ref}`recipes-pacing` uses a Lua script on that
client to pace requests to a third-party host.

## See also

- {doc}`appendix-redis`: the transport, its failure and budget contract,
  cluster routing, and the cache's commands.
- {doc}`queue-redis`: the queue over the same transport.
- {doc}`config`: every `REDIS_*` key and the named-connection
  convention.
- {doc}`telemetry`: a span per cache operation.
