<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/cache-redis</strong>
  <br>
  <strong>Redis-backed PSR-16 SimpleCache for Kinetis</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/cache-redis"><img src="https://img.shields.io/packagist/v/kinetis/cache-redis?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/cache-redis"><img src="https://img.shields.io/packagist/dt/kinetis/cache-redis" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/cache-redis"><img src="https://img.shields.io/packagist/php-v/kinetis/cache-redis" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/cache-redis"><img src="https://img.shields.io/packagist/l/kinetis/cache-redis" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

`Psr\SimpleCache\CacheInterface` over
[`kinetis/redis`](https://github.com/kinetis-dev/redis): non-blocking,
Revolt-native, single-node or Cluster, with TLS support.
This is the concrete Redis implementation `Kinetis\SimpleCache` (in
[`kinetis/framework`](https://github.com/kinetis-dev/framework) itself) leaves as an optional add-on: `NullSimpleCache`
ships in core so the interface always has *something* bound, and this
package supplies the real thing once you actually want it.

```php
use Kinetis\SimpleCache\RedisSimpleCache;

$cache = RedisSimpleCache::fromConfig($config)
    ?? throw new RuntimeException('No Redis cache connection is configured.');
$cache->set('key', 'value', ttl: 60);
$cache->dispose(); // closes the connection fromConfig() opened
```

`Kinetis\Container\AppScope::boot()` picks this up automatically once
installed: `REDIS_CLUSTER=true` + `REDIS_CLUSTER_SEEDS`, or
`REDIS_URL`/`REDIS_HOST` alone, binds `RedisSimpleCache`; none of them
set binds `NullSimpleCache`, with zero application code required either
way. Configuring Redis (`REDIS_HOST`/
`REDIS_CLUSTER`) without this package installed is a clear, immediate
error naming the package to install, not a silent fallback to
`NullSimpleCache`.

The cache `fromConfig()` returns owns the Redis connection it opened,
and `dispose()` closes it. `AppScope::boot()` registers that for the
cache it binds; a cache you build and bind yourself is yours to
dispose, with `$app->onDispose($cache->dispose(...))`. A cache
constructed directly around your own executor borrows it and closes
nothing. Ownership in full:
[kinetis.dev/docs/appendix-redis.html#redis-reference-cache-ownership](https://kinetis.dev/docs/appendix-redis.html#redis-reference-cache-ownership).

Beside PSR-16 it implements core's atomic capabilities, each one Redis
operation: `increment()`/`count()` (`AtomicCounterInterface`, for
`RateLimitMiddleware` and `AttemptThrottle`), `consume()`
(`AtomicConsumeInterface`, for single-use tokens), `add()`
(`AtomicAddInterface`, `SET NX EX`, for `IdempotencyMiddleware`'s
records), and `acquireLock()`/`releaseLock()` (`AtomicLockInterface`,
`SET NX EX` and a token-checking Lua script, for `CacheCoordinator`'s
`lock()` and `remember()` and `IdempotencyMiddleware`'s per-key lock).
`replace()` writes only over an existing key.

Redis transport and serialization failures arrive as
`Kinetis\SimpleCache\Exception\CacheException`, which implements
`Psr\SimpleCache\CacheException` and names the operation, never the key.
A value the serializer cannot encode, and a stored value it cannot
decode, are failures like any other: `get()` reports one rather than
returning a miss or the default, and leaves the entry where it is.

## Configuration

Read from the environment (or `.env`) via `Kinetis\Config`. Every key
is scoped. With none of `REDIS_URL`/`REDIS_HOST`/`REDIS_CLUSTER` set,
Redis is simply off and `CacheInterface` binds to `NullSimpleCache`.

| Key | Default | Purpose |
|---|---|---|
| `REDIS_URL` | none | Full `redis://` URI; wins over the discrete keys. |
| `REDIS_HOST` | none | Server host. |
| `REDIS_PORT` | `6379` | Port. |
| `REDIS_PASSWORD` | none | Password. |
| `REDIS_DATABASE` | `0` | Database index (single-node only; Cluster has no `SELECT`). |
| `REDIS_TIMEOUT` | `5` | Operation budget, seconds: connect, reply, and cluster redirects together. |
| `REDIS_TLS` | `false` | Connect over TLS. |
| `REDIS_TLS_VERIFY_PEER` | `true` | Verify the server certificate. |
| `REDIS_TLS_CA_FILE` | none | CA certificate for verification. |
| `REDIS_CLUSTER` | `false` | Use Redis Cluster mode. |
| `REDIS_CLUSTER_SEEDS` | none | Comma-separated seed nodes for Cluster bootstrap: `host:port`, or `[ipv6-address]:port` for an IPv6 node. |
| `REDIS_CACHE_NAMESPACE` | `default` | Key namespace this cache owns; keys are stored as `kinetis_cache:<namespace>:<key>`. |

Scoped keys follow the named-connection convention: the connection
name inserts after the first segment: `REDIS_HOST` + `cache2` → `REDIS_CACHE2_HOST`.
Full reference across every package:
[kinetis.dev/docs/config.html](https://kinetis.dev/docs/config.html).

## Installation

```sh
composer require kinetis/cache-redis
```

Requires PHP 8.5 or 8.6, [`kinetis/framework`](https://github.com/kinetis-dev/framework), and
[`kinetis/redis`](https://github.com/kinetis-dev/redis). Full documentation:
[kinetis.dev/docs/redis.html](https://kinetis.dev/docs/redis.html)
(this runtime cache, its configuration, and the transport underneath).
It is unrelated to
[kinetis.dev/docs/caching.html](https://kinetis.dev/docs/caching.html),
which covers Kinetis's build-time compiled artifact.

## License

MIT. See [LICENSE](LICENSE).
