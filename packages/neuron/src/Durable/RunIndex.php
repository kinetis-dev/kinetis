<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;

/**
 * Where durable runs stand, one row per workflow ID in
 * `kinetis_neuron_run_index`: so the sweeper finds the runs that are due
 * and prune finds the old ones without listing every partition.
 * Application-scoped.
 *
 * A row is a hint. Every action reads the run itself first and acts on
 * what Neuron holds; a row that disagrees is rewritten, and a lost write
 * delays recovery until a later write or the repair scan, never repeats
 * work. `due_at` and `updated_at` are Unix seconds.
 */
final readonly class RunIndex
{
    /** A run AgentRuns::abandon() discarded: its partition is gone, its messages stay until prune. */
    public const string ABANDONED = 'abandoned';

    private const string TABLE = 'kinetis_neuron_run_index';

    public function __construct(private MysqlLink|PostgresLink $link) {}

    public function put(string $workflowId, string $status, ?int $dueAt): void
    {
        $this->link->execute(
            'INSERT INTO ' . self::TABLE . ' (workflow_hash, workflow_id, status, due_at, updated_at) VALUES (?, ?, ?, ?, ?)'
            . ($this->link instanceof PostgresLink
                ? ' ON CONFLICT (workflow_hash) DO UPDATE SET status = EXCLUDED.status, due_at = EXCLUDED.due_at, updated_at = EXCLUDED.updated_at'
                : ' ON DUPLICATE KEY UPDATE status = VALUES(status), due_at = VALUES(due_at), updated_at = VALUES(updated_at)'),
            [hash('sha256', $workflowId), $workflowId, $status, $dueAt, time()],
        );
    }

    public function forget(string $workflowId): void
    {
        $this->link->execute('DELETE FROM ' . self::TABLE . ' WHERE workflow_hash = ?', [hash('sha256', $workflowId)]);
    }

    /**
     * Deletes the row only while it still says what the caller read, so a
     * run that started again since keeps its row.
     */
    public function forgetIfUnchanged(string $workflowId, string $status, int $updatedAt): void
    {
        $this->link->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE workflow_hash = ? AND status = ? AND updated_at = ?',
            [hash('sha256', $workflowId), $status, $updatedAt],
        );
    }

    /**
     * The workflow IDs whose row is due at $now, earliest first.
     *
     * @return list<string>
     */
    public function due(int $now, int $limit): array
    {
        return $this->ids(
            'SELECT workflow_id FROM ' . self::TABLE . " WHERE due_at <= ? ORDER BY due_at LIMIT {$limit}",
            [$now],
        );
    }

    /**
     * The workflow IDs of failed runs, least recently written first.
     *
     * @return list<string>
     */
    public function failed(int $limit): array
    {
        return $this->ids(
            'SELECT workflow_id FROM ' . self::TABLE . " WHERE status = 'failed' ORDER BY updated_at LIMIT {$limit}",
            [],
        );
    }

    /**
     * Completed, failed and abandoned runs written before $cutoff, oldest
     * first. A running or suspended run is never a candidate.
     *
     * @return list<array{workflowId: string, status: string, updatedAt: int}>
     */
    public function settledBefore(int $cutoff, int $limit): array
    {
        $rows = [];
        /** @var array{workflow_id: string, status: string, updated_at: int|string} $row */
        foreach ($this->link->execute(
            'SELECT workflow_id, status, updated_at FROM ' . self::TABLE
            . " WHERE status IN ('completed', 'failed', '" . self::ABANDONED . "') AND updated_at < ? ORDER BY updated_at LIMIT {$limit}",
            [$cutoff],
        ) as $row) {
            $rows[] = [
                'workflowId' => $row['workflow_id'],
                'status' => $row['status'],
                'updatedAt' => (int) $row['updated_at'],
            ];
        }

        return $rows;
    }

    /**
     * @param list<int> $params
     * @return list<string>
     */
    private function ids(string $sql, array $params): array
    {
        $ids = [];
        /** @var array{workflow_id: string} $row both callers select workflow_id alone */
        foreach ($this->link->execute($sql, $params) as $row) {
            $ids[] = $row['workflow_id'];
        }

        return $ids;
    }
}
