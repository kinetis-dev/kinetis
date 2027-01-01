<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache;

use Amp\Redis\RedisException;
use Amp\Serialization\NativeSerializer;
use Amp\Serialization\SerializationException;
use Amp\Serialization\Serializer;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Kinetis\Config\Config;
use Kinetis\Redis\QueryExecutor;
use Kinetis\Redis\RoutedExecutor;
use Kinetis\SimpleCache\Exception\CacheException;
use Kinetis\SimpleCache\Exception\InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

use function Kinetis\Async\concurrently;

/**
 * PSR-16 SimpleCache over `Kinetis\Redis\RoutedExecutor`, serving a
 * single node and a Redis Cluster through the same class: the executor
 * routes each key, and the only behaviour that differs is whether one
 * command may name keys from more than one slot.
 *
 * Values are serialized with the `Amp\Serialization\NativeSerializer`
 * `Amp\Redis\RedisCache` itself uses, so any serializable PHP value can
 * be stored as PSR-16 requires.
 *
 * Every physical key is written as `kinetis_cache:<namespace>:<key>`,
 * which is what keeps `clear()` off keys this cache did not write and
 * separates it from queue keys and unrelated data in the same database.
 * The prefix carries no `{}` hash tag, so keys still spread across
 * cluster slots.
 *
 * Not constructed unless Redis is configured; see fromConfig().
 * `AppScope::boot()` binds `NullSimpleCache` otherwise. Construction
 * opens no connection, so a configured but momentarily unreachable
 * server fails at the first cache call rather than at boot.
 *
 * The executor is borrowed unless construction hands over its close:
 * fromConfig() opens its own and passes `close(...)` as the disposer,
 * while a directly constructed cache without one leaves the executor to
 * whoever passed it. See {@see DisposableCacheInterface} for who
 * registers dispose().
 */
final class RedisSimpleCache implements
    CacheInterface,
    AtomicCounterInterface,
    AtomicConsumeInterface,
    AtomicAddInterface,
    AtomicLockInterface,
    DisposableCacheInterface
{
    /**
     * Enough per round trip to keep a large keyspace scan moving without
     * building an unbounded reply or delete.
     */
    private const int SCAN_COUNT = 512;

    private const int UNLINK_CHUNK = 256;

    private const string DEFAULT_NAMESPACE = 'default';

    private readonly string $prefix;

    /**
     * @param ?Closure(): void $disposer closes $client; null borrows it
     */
    public function __construct(
        private readonly RoutedExecutor $client,
        string $namespace = self::DEFAULT_NAMESPACE,
        private readonly Serializer $serializer = new NativeSerializer(),
        private ?Closure $disposer = null,
    ) {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $namespace) !== 1) {
            throw new InvalidArgumentException(
                "Invalid cache namespace \"{$namespace}\": use letters, digits, underscores and dashes only.",
            );
        }

        $this->prefix = "kinetis_cache:{$namespace}:";
    }

    /**
     * Builds a configured instance, or null when Redis is not configured
     * at all, the case `AppScope::boot()` falls back to
     * `NullSimpleCache` for.
     *
     * `REDIS_CLUSTER=true` selects the cluster client and requires
     * `REDIS_CLUSTER_SEEDS`; otherwise `REDIS_URL` or
     * `REDIS_HOST` selects a single node. `$connection` selects a named
     * connection via `Config::scopedKey()`, and
     * `REDIS_CACHE_NAMESPACE` names the key namespace this instance
     * owns.
     */
    public static function fromConfig(Config $config, string $connection = 'default'): ?self
    {
        $client = RedisConnectionFactory::fromConfig($config, $connection);

        if ($client === null) {
            return null;
        }

        return new self(
            $client,
            $config->string(Config::scopedKey('REDIS_CACHE_NAMESPACE', $connection), self::DEFAULT_NAMESPACE),
            disposer: $client->close(...),
        );
    }

    /**
     * Closes the executor this cache owns, if it was given one to own.
     * The disposer is dropped before it runs, so a second call closes
     * nothing a second time.
     */
    #[\Override]
    public function dispose(): void
    {
        $disposer = $this->disposer;
        $this->disposer = null;
        $disposer?->__invoke();
    }

    /**
     * INCR and EXPIRE in one script, so the value a caller receives is
     * its own and never one another caller also received. The counter
     * holds a bare integer rather than a serialized value, which is why
     * count() exists and get() must not be used to read it.
     */
    #[\Override]
    public function increment(string $key, int $ttlSeconds): int
    {
        $physical = $this->physical($key);

        $value = $this->guard('increment', fn (): mixed => $this->client->script(
            $physical,
            "local v = redis.call('INCR', KEYS[1]) redis.call('EXPIRE', KEYS[1], ARGV[1]) return v",
            [$physical],
            [(string) $ttlSeconds],
        ));

        return is_numeric($value) ? (int) $value : 0;
    }

    #[\Override]
    public function count(string $key): int
    {
        $physical = $this->physical($key);
        $value = $this->guard('count', fn (): mixed => $this->client->executeKeyed($physical, 'GET', $physical));

        return is_numeric($value) ? (int) $value : 0;
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $physical = $this->physical($key);

        return $this->guard('get', function () use ($physical, $default): mixed {
            $value = $this->client->executeKeyed($physical, 'GET', $physical);

            return is_string($value) ? $this->serializer->unserialize($value) : $default;
        });
    }

    /**
     * GET and DEL in one script, the same shape increment()'s INCR+EXPIRE
     * already uses, so a value two callers both try to consume is
     * returned to at most one of them, never both.
     */
    #[\Override]
    public function consume(string $key, mixed $default = null): mixed
    {
        $physical = $this->physical($key);

        return $this->guard('consume', function () use ($physical, $default): mixed {
            $value = $this->client->script(
                $physical,
                "local v = redis.call('GET', KEYS[1]) if v then redis.call('DEL', KEYS[1]) end return v",
                [$physical],
            );

            return is_string($value) ? $this->serializer->unserialize($value) : $default;
        });
    }

    #[\Override]
    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $physical = $this->physical($key);
        $seconds = self::ttlInSeconds($ttl);

        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $this->guard('set', function () use ($physical, $value, $seconds): void {
            $payload = $this->serializer->serialize($value);

            $seconds !== null
                ? $this->client->executeKeyed($physical, 'SET', $physical, $payload, 'EX', $seconds)
                : $this->client->executeKeyed($physical, 'SET', $physical, $payload);
        });

        return true;
    }

    /**
     * `SET key value EX ttl XX`: one round trip that writes only if the
     * key is there, and reports false when it is not. Redis answers a
     * refused XX write with a null reply.
     *
     * Not part of PSR-16, which has no conditional write at all. It
     * exists for a caller that must not recreate a record another
     * process removed: `kinetis/session`'s terminal update rule.
     */
    public function replace(string $key, mixed $value, int $ttlSeconds): bool
    {
        $physical = $this->physical($key);

        return $this->guard('replace', fn (): mixed => $this->client->executeKeyed(
            $physical,
            'SET',
            $physical,
            $this->serializer->serialize($value),
            'EX',
            $ttlSeconds,
            'XX',
        )) !== null;
    }

    /**
     * `SET key value NX EX ttl`: one round trip that writes only if the
     * key is absent, and reports false when it is there. Redis answers a
     * refused NX write with a null reply, the same reply replace() reads
     * for a refused XX write.
     */
    #[\Override]
    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        $physical = $this->physical($key);

        return $this->guard('add', fn (): mixed => $this->client->executeKeyed(
            $physical,
            'SET',
            $physical,
            $this->serializer->serialize($value),
            'EX',
            $ttlSeconds,
            'NX',
        )) !== null;
    }

    /**
     * `SET key token NX EX ttl`, add()'s command with the token stored
     * raw rather than serialized, so releaseLock()'s script compares it
     * byte for byte.
     */
    #[\Override]
    public function acquireLock(string $key, string $token, int $ttlSeconds): bool
    {
        $physical = $this->physical($key);

        return $this->guard('acquireLock', fn (): mixed => $this->client->executeKeyed(
            $physical,
            'SET',
            $physical,
            $token,
            'EX',
            $ttlSeconds,
            'NX',
        )) !== null;
    }

    /**
     * GET, compare and DEL in one script, so a holder whose lock expired
     * never deletes the key a later holder acquired.
     */
    #[\Override]
    public function releaseLock(string $key, string $token): bool
    {
        $physical = $this->physical($key);

        return $this->guard('releaseLock', fn (): mixed => $this->client->script(
            $physical,
            "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end",
            [$physical],
            [$token],
        )) === 1;
    }

    #[\Override]
    public function delete(string $key): bool
    {
        $physical = $this->physical($key);
        $this->guard('delete', fn (): mixed => $this->client->executeKeyed($physical, 'DEL', $physical));

        return true;
    }

    /**
     * Removes this cache's own keys, and nothing else, by scanning each
     * current master for the namespace prefix and unlinking what it
     * finds.
     *
     * This is not atomic and not a snapshot: a key written after its
     * node's scan has passed survives, and a key migrating between two
     * nodes can be missed. It also costs one pass over each node's whole
     * keyspace, since `SCAN MATCH` filters server-side after reading.
     * Use it to reset a cache, not as part of request handling.
     */
    #[\Override]
    public function clear(): bool
    {
        $this->guard('clear', function (): void {
            concurrently(array_map(
                fn (QueryExecutor $node): \Closure => fn (): null => $this->clearNode($node),
                $this->client->nodes(),
            ));
        });

        return true;
    }

    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = self::normalizeKeys($keys);

        if ($keys === []) {
            return [];
        }

        $physical = array_map($this->physical(...), $keys);

        if ($this->client->allowsCrossSlotKeys()) {
            $raw = $this->guard('getMultiple', fn (): mixed => $this->client->executeKeyed($physical[0], 'MGET', ...$physical));
            $values = is_array($raw) ? array_values($raw) : [];
        } else {
            // Redis Cluster rejects any multi-key command whose keys do
            // not all share one slot, so each key is its own command,
            // dispatched concurrently.
            $values = concurrently(array_map(
                fn (string $one): \Closure => fn (): mixed => $this->guard(
                    'getMultiple',
                    fn (): mixed => $this->client->executeKeyed($one, 'GET', $one),
                ),
                $physical,
            ));
        }

        return $this->guard('getMultiple', function () use ($keys, $values, $default): array {
            $result = [];

            foreach ($keys as $index => $key) {
                $value = $values[$index] ?? null;
                $result[$key] = is_string($value) ? $this->serializer->unserialize($value) : $default;
            }

            return $result;
        });
    }

    /**
     * Redis's own MSET has no per-key TTL option, so a bulk set with a
     * shared $ttl is a loop of individual SET...EX calls, not one atomic
     * round trip.
     *
     * @param iterable<mixed, mixed> $values
     */
    #[\Override]
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set(self::keyString($key), $value, $ttl);
        }

        return true;
    }

    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = self::normalizeKeys($keys);

        if ($keys === []) {
            return true;
        }

        $physical = array_map($this->physical(...), $keys);

        if ($this->client->allowsCrossSlotKeys()) {
            $this->guard('deleteMultiple', fn (): mixed => $this->client->executeKeyed($physical[0], 'DEL', ...$physical));

            return true;
        }

        concurrently(array_map(
            fn (string $one): \Closure => fn (): mixed => $this->guard(
                'deleteMultiple',
                fn (): mixed => $this->client->executeKeyed($one, 'DEL', $one),
            ),
            $physical,
        ));

        return true;
    }

    #[\Override]
    public function has(string $key): bool
    {
        $physical = $this->physical($key);

        return $this->guard('has', fn (): mixed => $this->client->executeKeyed($physical, 'EXISTS', $physical)) === 1;
    }

    private function clearNode(QueryExecutor $node): null
    {
        $pattern = addcslashes($this->prefix, '\\*?[]') . '*';
        $cursor = '0';

        do {
            $page = $node->execute('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);

            if (!is_array($page) || !is_array($page[1] ?? null)) {
                return null;
            }

            $next = $page[0] ?? null;

            if (!is_string($next) && !is_int($next)) {
                return null;
            }

            $cursor = (string) $next;
            $keys = [];

            foreach ($page[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            // One node still spans many slots, and a cluster rejects a
            // multi-key command whose keys do not all share one, so only
            // a single node deletes a page in batches.
            $batches = $this->client->allowsCrossSlotKeys()
                ? array_chunk($keys, self::UNLINK_CHUNK)
                : array_map(static fn (string $key): array => [$key], $keys);

            foreach ($batches as $batch) {
                $node->execute('UNLINK', ...$batch);
            }
        } while ($cursor !== '0');

        return null;
    }

    private function physical(string $key): string
    {
        self::assertValidKey($key);

        return $this->prefix . $key;
    }

    /**
     * The one failure boundary every operation runs inside: a transport
     * failure and a value the serializer cannot encode or decode both
     * leave this class as the PSR-16 exception, so no serializer call
     * belongs outside it.
     *
     * A cache key can be a session identifier or a token hash, so the
     * failure names the operation and never the key.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function guard(string $name, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (RedisException | SerializationException $e) {
            throw CacheException::forOperation($name, $e);
        }
    }

    private static function ttlInSeconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl === null || is_int($ttl)) {
            return $ttl;
        }

        $now = new DateTimeImmutable();

        return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
    }

    /**
     * @param iterable<mixed, mixed> $keys
     * @return list<string>
     */
    private static function normalizeKeys(iterable $keys): array
    {
        $normalized = [];

        foreach ($keys as $key) {
            $key = self::keyString($key);
            self::assertValidKey($key);
            $normalized[] = $key;
        }

        return $normalized;
    }

    /**
     * PSR-16 keys are strings; an int is the key PHP made of a numeric
     * string in an array.
     */
    private static function keyString(mixed $key): string
    {
        if (is_int($key)) {
            return (string) $key;
        }

        if (!is_string($key)) {
            throw InvalidArgumentException::forKey(get_debug_type($key), 'must be a string.');
        }

        return $key;
    }

    /**
     * Per the PSR-16 spec: a key must be a non-empty string and must not
     * contain any of the characters reserved for future extensions.
     */
    private static function assertValidKey(string $key): void
    {
        if ($key === '') {
            throw InvalidArgumentException::forKey($key, 'must not be empty.');
        }

        if (preg_match('/[{}()\/\\\\@:]/', $key) === 1) {
            throw InvalidArgumentException::forKey($key, 'must not contain any of the reserved characters {}()/\@:.');
        }
    }
}
