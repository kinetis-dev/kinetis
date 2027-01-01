<?php

declare(strict_types=1);

namespace Kinetis\McpTasks;

use Closure;
use InvalidArgumentException;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;
use Psr\Log\LoggerInterface;

/**
 * The `kinetis_mcp_tasks` table: one row per task, holding what its
 * workflow run does not: the caller it belongs to, the tool and its
 * arguments, whether its client can answer a form, the requests it is
 * waiting on, and when it was created and last updated.
 *
 * A task expires {@see $ttlSeconds} after its last update, and an expired
 * row reads as no task at all until it is deleted. The table lives
 * on the workflow tables' database, so a row and the run it describes
 * commit together.
 *
 * Application-scoped and request-neutral: it holds a link, the TTL and
 * the clock, never a task.
 */
final readonly class TaskStore
{
    public const string TABLE = 'kinetis_mcp_tasks';

    /** The most expired tasks one expired() call returns. */
    public const int BATCH = 500;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param Closure(): int|null $now the current Unix time; the system
     *        clock when null
     */
    public function __construct(
        private MysqlLink|PostgresLink $link,
        private LoggerInterface $logger,
        public int $ttlSeconds,
        ?Closure $now = null,
    ) {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException("An MCP task's time to live must be at least one second, got {$ttlSeconds}.");
        }

        $this->now = $now ?? time(...);
    }

    public function now(): int
    {
        return ($this->now)();
    }

    /**
     * Runs $work in a transaction on the tasks' database.
     *
     * @template T
     * @param Closure(SqlTransaction): T $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        return new TransactionGuard($this->logger)->transaction($this->link, $work);
    }

    public function insert(
        SqlTransaction $tx,
        string $taskId,
        string $principalHash,
        ?string $principalClass,
        ?string $principalId,
        string $tool,
        string $arguments,
        bool $elicitation,
    ): void {
        $now = $this->now();
        $tx->execute(
            'INSERT INTO ' . self::TABLE . ' (task_id, principal_hash, principal_class, principal_id, tool, arguments, elicitation, input_requests, created_at, last_updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$taskId, $principalHash, $principalClass, $principalId, $tool, $arguments, $elicitation ? 1 : 0, '{}', $now, $now],
        );
    }

    /**
     * The task's row, or null when there is none or it has expired.
     *
     * @return array{task_id: string, principal_hash: string, principal_class: ?string, principal_id: ?string, tool: string, arguments: string, elicitation: bool, input_requests: string, created_at: int, last_updated_at: int}|null
     */
    public function find(string $taskId, ?SqlTransaction $on = null): ?array
    {
        /** @var array{task_id: string, principal_hash: string, principal_class: ?string, principal_id: ?string, tool: string, arguments: string, elicitation: int|string, input_requests: string, created_at: int|string, last_updated_at: int|string}|null $row */
        $row = ($on ?? $this->link)->execute(
            'SELECT task_id, principal_hash, principal_class, principal_id, tool, arguments, elicitation, input_requests, created_at, last_updated_at '
            . 'FROM ' . self::TABLE . ' WHERE task_id = ?',
            [$taskId],
        )->fetchRow();

        if ($row === null || (int) $row['last_updated_at'] + $this->ttlSeconds < $this->now()) {
            return null;
        }

        return [
            'task_id' => $row['task_id'],
            'principal_hash' => $row['principal_hash'],
            'principal_class' => $row['principal_class'],
            'principal_id' => $row['principal_id'],
            'tool' => $row['tool'],
            'arguments' => $row['arguments'],
            'elicitation' => (int) $row['elicitation'] === 1,
            'input_requests' => $row['input_requests'],
            'created_at' => (int) $row['created_at'],
            'last_updated_at' => (int) $row['last_updated_at'],
        ];
    }

    /**
     * Replaces the task's outstanding requests and marks it updated.
     *
     * @param array<string, array<string, mixed>> $inputRequests each key's
     *        request as `inputRequests` carries it
     */
    public function setInputRequests(SqlTransaction $tx, string $taskId, array $inputRequests): void
    {
        $tx->execute(
            'UPDATE ' . self::TABLE . ' SET input_requests = ?, last_updated_at = ? WHERE task_id = ?',
            [json_encode((object) $inputRequests, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->now(), $taskId],
        );
    }

    public function touch(SqlTransaction $tx, string $taskId): void
    {
        $tx->execute('UPDATE ' . self::TABLE . ' SET last_updated_at = ? WHERE task_id = ?', [$this->now(), $taskId]);
    }

    /**
     * Up to {@see BATCH} expired tasks' ids, the longest expired first.
     *
     * @return list<string>
     */
    public function expired(): array
    {
        $ids = [];

        foreach ($this->link->execute(
            'SELECT task_id FROM ' . self::TABLE . ' WHERE last_updated_at < ? ORDER BY last_updated_at, task_id LIMIT ' . self::BATCH,
            [$this->now() - $this->ttlSeconds],
        ) as $row) {
            /** @var array{task_id: string} $row */
            $ids[] = $row['task_id'];
        }

        return $ids;
    }

    /**
     * Deletes those of $taskIds that are still expired.
     *
     * @param non-empty-list<string> $taskIds
     * @return int the tasks deleted
     */
    public function deleteExpired(SqlTransaction $tx, array $taskIds): int
    {
        $in = implode(', ', array_fill(0, \count($taskIds), '?'));

        // Rechecked, so a task updated since expired() read it is kept.
        return (int) $tx->execute(
            'DELETE FROM ' . self::TABLE . " WHERE task_id IN ({$in}) AND last_updated_at < ?",
            [...$taskIds, $this->now() - $this->ttlSeconds],
        )->getRowCount();
    }
}
