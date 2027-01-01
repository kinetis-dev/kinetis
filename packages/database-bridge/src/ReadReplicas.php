<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Closure;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Exception\ConnectionException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The read replicas of one connection, for the worker's lifetime: one
 * pool per host, which replica is down, and the pick a request's
 * read-replica link reads from.
 *
 * Opened by the factory of the connection's "db.{name}" binding, with the
 * link it built, so its pools are warmed when the primary is and closed
 * with the application scope. An application replacement of that binding
 * never opens it, and its requests read the replacement.
 *
 * A replica that fails to connect, or whose connection dies under a
 * native driver, is down for COOLDOWN_SECONDS: no pick and no readiness
 * check reaches it, so no request pays a connect attempt on it, which the
 * mysqli driver makes blocking. The first pick after that tries it again.
 * There is no timer. While a replica's pool is built, which the native
 * Postgres driver suspends for, no other pick or check reaches it either,
 * so one pool build per replica is in flight at a time. A pool that was
 * built reconnects inside the read instead.
 *
 * @internal built by ConnectionFactory::readReplicas() for PackageBootstrap
 */
final class ReadReplicas
{
    private const float COOLDOWN_SECONDS = 30.0;

    /** @var array<int, MysqlLink|PostgresLink> keyed by host index, once connected */
    private array $pools = [];

    /** @var array<int, float> keyed by host index: when a down replica is tried again */
    private array $downUntil = [];

    /** @var array<int, true> keyed by host index: replicas connecting now */
    private array $connecting = [];

    private MysqlLink|PostgresLink|null $primary = null;

    private ?LoggerInterface $logger = null;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param non-empty-list<string> $hosts
     * @param Closure(string): (MysqlLink|PostgresLink) $connect builds and warms one
     *        host's pool, throwing ConnectionException when it cannot connect
     * @param (Closure(): float)|null $clock seconds on a monotonic clock
     */
    public function __construct(
        private readonly string $connection,
        private readonly array $hosts,
        private readonly Closure $connect,
        private readonly bool $fallsBack,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => \hrtime(true) / 1e9;
    }

    /**
     * Builds every replica's pool for $primary, the link the connection's
     * binding built. With the primary fallback, a replica that cannot
     * connect is logged and down; without it, its failure is thrown.
     *
     * @throws ConnectionException
     */
    public function open(MysqlLink|PostgresLink $primary, LoggerInterface $logger): void
    {
        $this->primary = $primary;
        $this->logger = $logger;

        foreach (\array_keys($this->hosts) as $index) {
            try {
                $this->pool($index);
            } catch (ConnectionException $e) {
                if (!$this->fallsBack) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Whether open() ran for $link, which is then the primary reads fall
     * back to.
     */
    public function routes(MysqlLink|PostgresLink $link): bool
    {
        return $this->primary !== null && $this->primary === $link;
    }

    public function fallsBack(): bool
    {
        return $this->fallsBack;
    }

    /**
     * A replica that is neither down nor connecting, picked uniformly,
     * connected first when its pool is not.
     *
     * @throws ConnectionException when every replica is down or
     *         connecting, or the one picked fails to connect, which marks
     *         it down
     */
    public function pick(): MysqlLink|PostgresLink
    {
        $now = ($this->clock)();
        $up = [];

        foreach (\array_keys($this->hosts) as $index) {
            if (($this->downUntil[$index] ?? 0.0) <= $now && !isset($this->connecting[$index])) {
                $up[] = $index;
            }
        }

        if ($up === []) {
            throw new ConnectionException(
                "Every read replica of the \"{$this->connection}\" database connection is down or connecting.",
            );
        }

        return $this->pool($up[\array_rand($up)]);
    }

    /**
     * Marks the replica whose pool is $pool down after $failure. False,
     * marking nothing, when $pool is none of them.
     */
    public function markDown(MysqlLink|PostgresLink $pool, Throwable $failure): bool
    {
        $index = \array_search($pool, $this->pools, true);

        if ($index === false) {
            return false;
        }

        $this->down($index, $failure);

        return true;
    }

    /**
     * One readiness check per replica, named after the connection's
     * binding and the replica's host.
     *
     * @return list<ReadReplicaReadinessCheck>
     */
    public function readinessChecks(string $binding): array
    {
        $checks = [];

        foreach ($this->hosts as $index => $host) {
            $checks[] = new ReadReplicaReadinessCheck($this, $index, "{$binding} replica {$host}");
        }

        return $checks;
    }

    /**
     * `SELECT 1` on the replica at $index. Nothing to check before open(),
     * which a replaced binding never runs. A down replica fails without
     * being reached until its cooldown ends, and a connecting one until it
     * connected; a connection failure marks it down.
     *
     * @throws ConnectionException
     */
    public function check(int $index): void
    {
        if ($this->primary === null) {
            return;
        }

        if (($this->downUntil[$index] ?? 0.0) > ($this->clock)()) {
            throw new ConnectionException("The read replica {$this->host($index)} is down.");
        }

        if (isset($this->connecting[$index])) {
            throw new ConnectionException("The read replica {$this->host($index)} is connecting.");
        }

        $pool = $this->pool($index);

        try {
            $pool->query('SELECT 1');
        } catch (ConnectionException $e) {
            $this->down($index, $e);

            throw $e;
        }
    }

    public function close(): void
    {
        $pools = $this->pools;
        $this->pools = [];

        foreach ($pools as $pool) {
            $pool->close();
        }
    }

    /**
     * @throws ConnectionException
     */
    private function pool(int $index): MysqlLink|PostgresLink
    {
        if (isset($this->pools[$index])) {
            return $this->pools[$index];
        }

        $this->connecting[$index] = true;

        try {
            $pool = ($this->connect)($this->host($index));
        } catch (ConnectionException $e) {
            $this->down($index, $e);

            throw $e;
        } finally {
            unset($this->connecting[$index]);
        }

        unset($this->downUntil[$index]);

        return $this->pools[$index] = $pool;
    }

    /**
     * The host at $index: every index here is a position in $this->hosts,
     * from readinessChecks() or pick().
     */
    private function host(int $index): string
    {
        return $this->hosts[$index] ?? throw new \LogicException("No read replica has the index {$index}.");
    }

    private function down(int $index, Throwable $failure): void
    {
        $this->downUntil[$index] = ($this->clock)() + self::COOLDOWN_SECONDS;
        $this->logger?->warning('A read replica of the {connection} database connection is down for {cooldown} seconds: {host}: {message}', [
            'connection' => $this->connection,
            'cooldown' => self::COOLDOWN_SECONDS,
            'host' => $this->host($index),
            'message' => $failure->getMessage(),
        ]);
    }
}
