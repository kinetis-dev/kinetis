<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\Exception\TransactionException;
use Kinetis\Persistence\TransactionGuard;
use Kinetis\Queue\QueueContract;
use Kinetis\Queue\QueueInterface;
use Kinetis\QueueSql\SqlQueue;
use Kinetis\Workflow\Exception\LeaseLost;
use Kinetis\Workflow\ExecuteWorkflow;
use Psr\Log\LoggerInterface;

/**
 * Every statement kinetis/workflow runs, on the link that holds the
 * workflow tables, and the continuation push that goes with them.
 *
 * Application-scoped and request-neutral: it holds the link, the queue
 * and settings, never a run. Each transaction runs through a fresh
 * TransactionGuard, which always ends it before returning.
 *
 * Times are this process's Unix seconds, so keep the workers' clocks
 * synchronized, as for the SQL queue's visibility timeout.
 *
 * @internal
 */
final readonly class WorkflowStore
{
    public const string RUNS = 'kinetis_workflow_runs';

    public const string STEPS = 'kinetis_workflow_steps';

    public const string SIGNALS = 'kinetis_workflow_signals';

    public const string RUNNING = 'running';

    public const string COMPLETED = 'completed';

    public const string FAILED = 'failed';

    /**
     * The longest wait woken by a delayed continuation: SQS caps a delay
     * at 900 seconds. A longer one is woken by workflow:recover.
     */
    public const int MAX_PUSH_DELAY_SECONDS = 900;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param ?Closure(): DateTimeImmutable $clock null reads the system clock, in UTC
     */
    public function __construct(
        private MysqlLink|PostgresLink $link,
        private QueueInterface $queue,
        private LoggerInterface $logger,
        private string $queueName = 'default',
        ?Closure $clock = null,
    ) {
        QueueContract::assertValidQueueName($queueName);
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function clock(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    public function now(): int
    {
        return $this->clock()->getTimestamp();
    }

    /**
     * Runs $work on $on when given, else in a transaction of its own on
     * the workflow link.
     *
     * @template T
     * @param Closure(SqlTransaction): T $work
     * @return T
     */
    public function transaction(?SqlTransaction $on, Closure $work): mixed
    {
        if ($on === null) {
            return new TransactionGuard($this->logger)->transaction($this->link, $work);
        }

        $own = $this->identityOf($this->link);
        $theirs = $this->identityOf($on);

        if ($own !== null && $theirs !== null && $own !== $theirs) {
            throw new InvalidArgumentException(
                "The transaction reaches {$theirs}, and the workflow tables are on {$own}.",
            );
        }

        return $work($on);
    }

    /**
     * Enqueues the job that continues $runId, in $transaction's unit of
     * work: on the transaction itself when the queue is a SqlQueue on
     * the same database, else once it commits.
     */
    public function pushContinuation(SqlTransaction $transaction, string $runId, int $delaySeconds = 0): void
    {
        $job = new ExecuteWorkflow($runId);
        $queue = $this->queue;
        $identity = $queue instanceof SqlQueue ? $queue->databaseIdentity() : null;

        if ($queue instanceof SqlQueue && $identity !== null && $identity === $this->identityOf($transaction)) {
            $queue->pushOn($transaction, $job, $delaySeconds, $this->queueName);

            return;
        }

        $queueName = $this->queueName;
        $transaction->afterCommit(static function () use ($queue, $job, $delaySeconds, $queueName): void {
            $queue->push($job, $delaySeconds, $queueName);
        });
    }

    public function push(string $runId): void
    {
        $this->queue->push(new ExecuteWorkflow($runId), 0, $this->queueName);
    }

    /**
     * Inserts a runnable run, due now. Returns false, writing nothing,
     * when a run already has the id.
     */
    public function insertRun(SqlTransaction $tx, string $id, string $workflow, string $args): bool
    {
        $now = $this->now();
        $insert = 'INSERT INTO ' . self::RUNS . ' (id, workflow, args, status, due_at, cancel_requested, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, 0, ?, ?)';
        $params = [$id, $workflow, $args, self::RUNNING, $now, $now, $now];

        if ($this->link instanceof PostgresLink) {
            // A unique violation would abort the caller's transaction.
            return $tx->execute($insert . ' ON CONFLICT (id) DO NOTHING', $params)->getRowCount() === 1;
        }

        try {
            $tx->execute($insert, $params);
        } catch (QueryException $e) {
            // MySQL rolls back the statement alone; the transaction goes on.
            if ($e->isUniqueViolation()) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Locks a run and returns its status, or null when no run has the id.
     */
    public function lockStatus(SqlTransaction $tx, string $id): ?string
    {
        /** @var ?array{status: string} $row */
        $row = $tx->execute('SELECT status FROM ' . self::RUNS . ' WHERE id = ? FOR UPDATE', [$id])->fetchRow();

        return $row === null ? null : $row['status'];
    }

    /**
     * Makes a running run due now.
     */
    public function wake(SqlTransaction $tx, string $id): void
    {
        $now = $this->now();
        $tx->execute('UPDATE ' . self::RUNS . ' SET due_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
    }

    public function insertSignal(SqlTransaction $tx, string $runId, string $name, string $payload): void
    {
        $tx->execute(
            'INSERT INTO ' . self::SIGNALS . ' (run_id, name, payload, received_at) VALUES (?, ?, ?, ?)',
            [$runId, $name, $payload, $this->now()],
        );
    }

    public function requestCancel(SqlTransaction $tx, string $id): void
    {
        $now = $this->now();
        $tx->execute(
            'UPDATE ' . self::RUNS . ' SET cancel_requested = 1, due_at = ?, updated_at = ? WHERE id = ?',
            [$now, $now, $id],
        );
    }

    /**
     * @return ?array{workflow: string, args: string, status: string, result: ?string, failure_class: ?string, failure_message: ?string, cancel_requested: int|string}
     */
    public function readRun(string $id): ?array
    {
        /** @var ?array{workflow: string, args: string, status: string, result: ?string, failure_class: ?string, failure_message: ?string, cancel_requested: int|string} */
        return $this->link->execute(
            'SELECT workflow, args, status, result, failure_class, failure_message, cancel_requested FROM ' . self::RUNS . ' WHERE id = ?',
            [$id],
        )->fetchRow();
    }

    /**
     * Whether cancellation of the run has been requested: its one column,
     * read without a lock.
     */
    public function cancelRequested(string $id): bool
    {
        /** @var ?array{cancel_requested: int|string} $row */
        $row = $this->link->execute('SELECT cancel_requested FROM ' . self::RUNS . ' WHERE id = ?', [$id])->fetchRow();

        return $row !== null && (int) $row['cancel_requested'] === 1;
    }

    /**
     * Claims a runnable, due run whose lease is absent or expired, under
     * $token, and reports whether it did.
     */
    public function claim(RunLease $lease, string $owner, int $leaseSeconds): bool
    {
        $now = $this->now();

        return $this->link->execute(
            'UPDATE ' . self::RUNS . ' SET lease_owner = ?, lease_token = ?, lease_expires_at = ?, updated_at = ? '
            . 'WHERE id = ? AND status = ? AND due_at IS NOT NULL AND due_at <= ? '
            . 'AND (lease_token IS NULL OR lease_expires_at <= ?)',
            [$owner, $lease->token, $now + $leaseSeconds, $now, $lease->runId, self::RUNNING, $now, $now],
        )->getRowCount() === 1;
    }

    /**
     * @return array<int, StepRecord> keyed by seq
     */
    public function steps(string $runId): array
    {
        $records = [];
        $rows = $this->link->execute(
            'SELECT seq, kind, name, outcome, result, failure_class, failure_message, attempts, wake_at FROM '
            . self::STEPS . ' WHERE run_id = ? ORDER BY seq',
            [$runId],
        );

        /** @var array{seq: int|string, kind: string, name: string, outcome: string, result: ?string, failure_class: ?string, failure_message: ?string, attempts: int|string, wake_at: int|string|null} $row */
        foreach ($rows as $row) {
            $seq = (int) $row['seq'];
            $records[$seq] = new StepRecord(
                $seq,
                StepKind::from($row['kind']),
                $row['name'],
                StepOutcome::from($row['outcome']),
                $row['result'] === null ? null : Wire::decode($row['result']),
                $row['failure_class'],
                $row['failure_message'],
                (int) $row['attempts'],
                $row['wake_at'] === null ? null : (int) $row['wake_at'],
            );
        }

        return $records;
    }

    /**
     * Runs $work in a transaction fenced on the lease: the run's row is
     * locked first, and a run no longer leased under this token throws
     * LeaseLost before anything is written. With $renew the lease is
     * extended by $leaseSeconds from now. $work receives whether
     * cancellation has been requested.
     *
     * @template T
     * @param Closure(SqlTransaction, bool): T $work
     * @return T
     */
    public function checkpoint(RunLease $lease, int $leaseSeconds, Closure $work, bool $renew = true): mixed
    {
        return new TransactionGuard($this->logger)->transaction(
            $this->link,
            function (SqlTransaction $tx) use ($lease, $leaseSeconds, $work, $renew): mixed {
                /** @var ?array{cancel_requested: int|string} $row */
                $row = $tx->execute(
                    'SELECT cancel_requested FROM ' . self::RUNS . ' WHERE id = ? AND lease_token = ? FOR UPDATE',
                    [$lease->runId, $lease->token],
                )->fetchRow();

                if ($row === null) {
                    throw new LeaseLost($lease->runId);
                }

                if ($renew) {
                    $now = $this->now();
                    $tx->execute(
                        'UPDATE ' . self::RUNS . ' SET lease_expires_at = ?, updated_at = ? WHERE id = ?',
                        [$now + $leaseSeconds, $now, $lease->runId],
                    );
                }

                return $work($tx, (int) $row['cancel_requested'] === 1);
            },
        );
    }

    /**
     * A failure message is stored as Wire::failureMessage() bounds it,
     * here and in settle().
     */
    public function recordStep(
        SqlTransaction $tx,
        string $runId,
        int $seq,
        StepKind $kind,
        string $name,
        StepOutcome $outcome,
        bool $exists,
        ?string $result = null,
        ?string $failureClass = null,
        ?string $failureMessage = null,
        int $attempts = 0,
        ?int $wakeAt = null,
    ): void {
        $failureMessage = $failureMessage === null ? null : Wire::failureMessage($failureMessage);
        $values = [$outcome->value, $result, $failureClass, $failureMessage, $attempts, $wakeAt, $this->now()];

        if ($exists) {
            $tx->execute(
                'UPDATE ' . self::STEPS . ' SET outcome = ?, result = ?, failure_class = ?, failure_message = ?, attempts = ?, '
                . 'wake_at = ?, recorded_at = ? WHERE run_id = ? AND seq = ?',
                [...$values, $runId, $seq],
            );

            return;
        }

        $tx->execute(
            'INSERT INTO ' . self::STEPS . ' (run_id, seq, kind, name, outcome, result, failure_class, failure_message, '
            . 'attempts, wake_at, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$runId, $seq, $kind->value, $name, ...$values],
        );
    }

    /**
     * The oldest unconsumed signal of $name for the run, locked, as
     * [id, payload], or null.
     *
     * @return ?array{int, string}
     */
    public function nextSignal(SqlTransaction $tx, string $runId, string $name): ?array
    {
        /** @var ?array{id: int|string, payload: string} $row */
        $row = $tx->execute(
            'SELECT id, payload FROM ' . self::SIGNALS . ' WHERE run_id = ? AND name = ? AND consumed_seq IS NULL '
            . 'ORDER BY id LIMIT 1 FOR UPDATE',
            [$runId, $name],
        )->fetchRow();

        return $row === null ? null : [(int) $row['id'], $row['payload']];
    }

    public function consumeSignal(SqlTransaction $tx, int $signalId, int $seq): void
    {
        $tx->execute('UPDATE ' . self::SIGNALS . ' SET consumed_seq = ? WHERE id = ?', [$seq, $signalId]);
    }

    /**
     * Releases the lease and leaves the run due at $dueAt, or not due at
     * all for null. A wake within MAX_PUSH_DELAY_SECONDS gets a delayed
     * continuation; a later or absent one waits for workflow:recover or a
     * signal.
     */
    public function park(SqlTransaction $tx, string $runId, ?int $dueAt): void
    {
        $now = $this->now();
        $tx->execute(
            'UPDATE ' . self::RUNS . ' SET due_at = ?, lease_owner = NULL, lease_token = NULL, lease_expires_at = NULL, '
            . 'updated_at = ? WHERE id = ?',
            [$dueAt, $now, $runId],
        );

        if ($dueAt !== null && $dueAt - $now <= self::MAX_PUSH_DELAY_SECONDS) {
            $this->pushContinuation($tx, $runId, max(0, $dueAt - $now));
        }
    }

    public function settle(SqlTransaction $tx, string $runId, string $status, ?string $result, ?string $failureClass, ?string $failureMessage): void
    {
        $now = $this->now();
        $tx->execute(
            'UPDATE ' . self::RUNS . ' SET status = ?, result = ?, failure_class = ?, failure_message = ?, due_at = NULL, '
            . 'lease_owner = NULL, lease_token = NULL, lease_expires_at = NULL, settled_at = ?, updated_at = ? WHERE id = ?',
            [$status, $result, $failureClass, $failureMessage === null ? null : Wire::failureMessage($failureMessage), $now, $now, $runId],
        );
    }

    /**
     * Runnable runs a claim would accept now, after $afterId in id order.
     *
     * @return list<string>
     */
    public function claimable(string $afterId, int $limit): array
    {
        $now = $this->now();
        $ids = [];

        /** @var array{id: string} $row */
        foreach ($this->link->execute(
            'SELECT id FROM ' . self::RUNS . ' WHERE status = ? AND due_at IS NOT NULL AND due_at <= ? '
            . 'AND (lease_token IS NULL OR lease_expires_at <= ?) AND id > ? ORDER BY id LIMIT ' . $limit,
            [self::RUNNING, $now, $now, $afterId],
        ) as $row) {
            $ids[] = $row['id'];
        }

        return $ids;
    }

    /**
     * Deletes up to $limit settled runs settled before $cutoff, with
     * their steps and signals, and returns how many runs it deleted.
     */
    public function pruneBatch(int $cutoff, int $limit): int
    {
        $ids = [];

        /** @var array{id: string} $row */
        foreach ($this->link->execute(
            'SELECT id FROM ' . self::RUNS . ' WHERE status IN (?, ?) AND settled_at < ? ORDER BY settled_at LIMIT ' . $limit,
            [self::COMPLETED, self::FAILED, $cutoff],
        ) as $row) {
            $ids[] = $row['id'];
        }

        if ($ids === []) {
            return 0;
        }

        $in = implode(', ', array_fill(0, \count($ids), '?'));

        return $this->transaction(null, static function (SqlTransaction $tx) use ($ids, $in): int {
            $tx->execute('DELETE FROM ' . self::STEPS . " WHERE run_id IN ({$in})", $ids);
            $tx->execute('DELETE FROM ' . self::SIGNALS . " WHERE run_id IN ({$in})", $ids);

            return (int) $tx->execute('DELETE FROM ' . self::RUNS . " WHERE id IN ({$in})", $ids)->getRowCount();
        });
    }

    private function identityOf(SqlLink $link): ?string
    {
        if (!$link instanceof ReportsDatabaseIdentity) {
            return null;
        }

        // An ORM SessionTransaction throws when the transaction it wraps names no database.
        try {
            return $link->databaseIdentity();
        } catch (TransactionException) {
            return null;
        }
    }
}
