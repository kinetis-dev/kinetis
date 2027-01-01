<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Exception\ConnectionException;

use function Kinetis\Persistence\executeAll;

/**
 * What MysqlReadReplicaLink and PostgresReadReplicaLink share: one safe
 * HTTP request's view of a connection with read replicas.
 *
 * Every statement sent to the link itself (query(), execute(),
 * executeAll(), beginTransaction()) runs on the primary and pins the
 * request to it, since the link cannot tell a read from a write. reader()
 * answers the primary once pinned, and otherwise the one replica this
 * request picked on its first read. A request pinned in one Fiber is
 * pinned in every Fiber of it, its concurrently() tasks included: they
 * share the request's link.
 *
 * A connection failure on the replica, reported to readerFailed(), marks
 * it down. With the primary fallback the request is pinned and the read
 * moves to the primary; without it the failure stands and the request's
 * next read picks a replica again.
 */
trait RoutesToReadReplicas
{
    private bool $pinned = false;

    private MysqlLink|PostgresLink|null $replica = null;

    private bool $replicaFailed = false;

    public function reader(): MysqlLink|PostgresLink
    {
        if ($this->pinned) {
            return $this->primary;
        }

        if ($this->replica !== null) {
            return $this->replica;
        }

        try {
            $picked = $this->replicas->pick();
        } catch (ConnectionException $e) {
            if (!$this->replicas->fallsBack()) {
                throw $e;
            }

            $this->pinned = true;

            return $this->primary;
        }

        // pick() may suspend to connect while another Fiber of this
        // request writes or picks: the request stays pinned, and keeps the
        // replica it picked first.
        // @phpstan-ignore if.alwaysFalse (pick() suspends, and another Fiber of the request can pin it meanwhile)
        if ($this->pinned) {
            return $this->primary;
        }

        return $this->replica ??= $picked;
    }

    /**
     * Decided by the link that failed, not by whether the request is
     * pinned yet: a concurrently() task still reading the replica when
     * another task pinned the request, or when the replica already failed
     * another task's read, moves its read to the primary too. The replica
     * is marked down once per request. Without the fallback the request
     * drops the replica, so its next read does not reach it.
     */
    public function readerFailed(MysqlLink|PostgresLink $reader, ConnectionException $failure): void
    {
        if ($reader !== $this->replica) {
            throw $failure;
        }

        if (!$this->replicas->fallsBack()) {
            $this->replica = null;
            $this->replicas->markDown($reader, $failure);

            throw $failure;
        }

        if (!$this->replicaFailed) {
            $this->replicaFailed = true;
            $this->replicas->markDown($reader, $failure);
        }

        $this->pinned = true;
    }

    public function query(string $sql): SqlResult
    {
        $this->pinned = true;

        return $this->primary->query($sql);
    }

    /**
     * @param list<mixed> $params
     */
    public function execute(string $sql, array $params = []): SqlResult
    {
        $this->pinned = true;

        return $this->primary->execute($sql, $params);
    }

    /**
     * @param list<array{string, list<mixed>}> $statements
     * @return list<SqlResult>
     */
    public function executeAll(array $statements): array
    {
        $this->pinned = true;

        return executeAll($this->primary, $statements);
    }

    public function databaseIdentity(): string
    {
        return $this->primary->databaseIdentity();
    }

    public function jsonDepth(): int
    {
        return $this->primary->jsonDepth();
    }

    /**
     * Closes the primary, as close() on the application scope's link does.
     */
    public function close(): void
    {
        $this->primary->close();
    }

    public function isClosed(): bool
    {
        return $this->primary->isClosed();
    }
}
