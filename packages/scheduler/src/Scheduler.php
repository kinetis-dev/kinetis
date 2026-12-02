<?php

declare(strict_types=1);

namespace Kinetis\Scheduler;

use Closure;
use Kinetis\Async\Timer;
use Kinetis\Container\RequestScope;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\TransactionGuard;
use Kinetis\Queue\QueueInterface;
use Kinetis\Queue\SyncQueue;
use Kinetis\QueueSql\SqlQueue;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

use function Kinetis\Async\concurrently;

/**
 * Works out which slots are due, claims each one once in
 * `kinetis_schedule_claims`, and pushes its job onto the queue.
 *
 * A claim is one transaction: INSERT the (entry, slot) row, DELETE that
 * entry's claims more than a day older than the slot, push, COMMIT. A
 * unique violation on the INSERT means another scheduler claimed the
 * slot first, and the slot is skipped. With a SqlQueue the job row is
 * written on the claim's own transaction through pushOn(), so the slot
 * is enqueued exactly once; with any other durable queue the push runs
 * before the COMMIT, so a failed push rolls the claim back and a failed
 * COMMIT after a push leaves the slot unclaimed for a later pass, such as
 * a restarted scheduler's first, to enqueue again.
 *
 * With a SyncQueue the claim commits first and the job then runs inline
 * through push(), outside the claim's transaction. A job that throws
 * there is logged and counted as a failed pass; the claim stays, so the
 * slot is not run again.
 *
 * Each pass covers the slots in a window ending at the current time. A
 * slot more than WINDOW_SECONDS in the past when a pass reaches it is
 * dropped and never caught up.
 *
 * Holds only application-scoped collaborators and its own stop flag, so
 * one instance runs for a scheduler process's whole lifetime.
 */
final class Scheduler
{
    public const int WINDOW_SECONDS = 60;

    private const int RETENTION_SECONDS = 86400;

    private const string TABLE = 'kinetis_schedule_claims';

    private const float TICK_SECONDS = 1.0;

    private bool $stopping = false;

    /**
     * $clock exists for deterministic tests and returns Unix seconds;
     * null reads time().
     *
     * @param ?Closure(): int $clock
     */
    public function __construct(
        private readonly ScheduleRegistry $registry,
        private readonly SqlLink $link,
        private readonly QueueInterface $queue,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * Builds the scheduler over the services a command's scope resolves:
     * the compiled ScheduleRegistry, the default database link
     * kinetis/database-bridge binds when DB_CONNECTION is set, the bound
     * queue and the logger. A missing link or queue binding throws
     * LogicException naming the setting.
     */
    public static function fromScope(RequestScope $scope): self
    {
        if (!$scope->isRegistered(SqlLink::class)) {
            throw new LogicException(
                'kinetis/scheduler claims slots in the kinetis_schedule_claims table on the default database '
                . 'connection. Set DB_CONNECTION and the other DB_* keys.',
            );
        }

        if (!$scope->isRegistered(QueueInterface::class)) {
            throw new LogicException(
                'kinetis/scheduler enqueues every slot, and no queue is bound. Set QUEUE_CONNECTION, '
                . 'or bind a QueueInterface in bootstrap.php.',
            );
        }

        /** @var ScheduleRegistry $registry */
        $registry = $scope->get(ScheduleRegistry::class);
        /** @var SqlLink $link */
        $link = $scope->get(SqlLink::class);
        /** @var QueueInterface $queue */
        $queue = $scope->get(QueueInterface::class);
        /** @var LoggerInterface $logger */
        $logger = $scope->get(LoggerInterface::class);

        return new self($registry, $link, $queue, $logger);
    }

    /**
     * One pass over the slots in ($at − WINDOW_SECONDS, $at]. Returns
     * false when a job run inline by a SyncQueue threw; a claim or push
     * failure on any other queue throws.
     */
    public function runOnce(int $at): bool
    {
        return $this->enqueueDue($at - self::WINDOW_SECONDS, $at);
    }

    /**
     * Ticks once a second until stop() — or SIGTERM or SIGINT, with
     * ext-pcntl loaded — and then returns when its one-second wait ends,
     * without starting another tick. A tick in progress completes. The
     * first tick covers the last WINDOW_SECONDS, so a restart picks up
     * what came due while no scheduler ran; each later tick covers the
     * seconds since the previous one. A claim or push failure ends the
     * loop by throwing. The queue must store jobs for queue:work; with a
     * SyncQueue every job would run inside this loop, which is why
     * schedule:work refuses one.
     */
    public function work(): void
    {
        $this->listenForShutdownSignals();

        // Timer::delay() suspends the current Fiber, and the async
        // database drivers suspend it too, so the loop gets its own.
        concurrently([function (): void {
            $previous = $this->tick($this->now() - self::WINDOW_SECONDS);

            while (true) {
                Timer::delay(self::TICK_SECONDS);

                if ($this->stopping) {
                    return;
                }

                $previous = $this->tick($previous);
            }
        }]);
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * Whether this process can stop between ticks on SIGTERM. Without
     * ext-pcntl the signal ends the process where it stands; a claim
     * transaction cut short that way is rolled back by the database.
     */
    public static function supportsGracefulShutdown(): bool
    {
        return \function_exists('pcntl_async_signals') && \function_exists('pcntl_signal');
    }

    /**
     * Claims the slots due since $previous and returns the time the pass
     * covered up to. A clock that steps backwards waits until it passes
     * $previous again.
     */
    private function tick(int $previous): int
    {
        $now = $this->now();

        if ($now <= $previous) {
            return $previous;
        }

        $after = max($previous, $now - self::WINDOW_SECONDS);

        if ($after > $previous) {
            $this->logger->warning('The scheduler fell behind: slots due after {from} up to {to} were dropped.', [
                'from' => ScheduleEntry::formatSlot($previous),
                'to' => ScheduleEntry::formatSlot($after),
            ]);
        }

        $this->enqueueDue($after, $now);

        return $now;
    }

    private function enqueueDue(int $after, int $upTo): bool
    {
        $succeeded = true;

        foreach ($this->registry->entries() as $entry) {
            foreach ($entry->slotsBetween($after, $upTo) as $slot) {
                $succeeded = $this->claim($entry, $slot) && $succeeded;
            }
        }

        return $succeeded;
    }

    /**
     * Returns false only when a SyncQueue ran the job and it threw.
     */
    private function claim(ScheduleEntry $entry, int $slot): bool
    {
        $sync = $this->queue instanceof SyncQueue;
        $inserted = false;

        try {
            new TransactionGuard($this->logger)->transaction(
                $this->link,
                function (SqlTransaction $tx) use ($entry, $slot, $sync, &$inserted): void {
                    $tx->execute(
                        'INSERT INTO ' . self::TABLE . ' (entry_id, slot_at, claimed_at) VALUES (?, ?, ?)',
                        [$entry->id, self::timestamp($slot), self::timestamp($this->now())],
                    );
                    $inserted = true;

                    $tx->execute(
                        'DELETE FROM ' . self::TABLE . ' WHERE entry_id = ? AND slot_at < ?',
                        [$entry->id, self::timestamp($slot - self::RETENTION_SECONDS)],
                    );

                    if ($sync) {
                        return;
                    }

                    $job = $entry->jobFor($slot);

                    if ($this->queue instanceof SqlQueue) {
                        $this->queue->pushOn($tx, $job, 0, $entry->queue, $entry->maxAttempts);
                    } else {
                        $this->queue->push($job, 0, $entry->queue, $entry->maxAttempts);
                    }
                },
            );
        } catch (QueryException $e) {
            if (!$inserted && $e->isUniqueViolation()) {
                return true;
            }

            throw $e;
        }

        if ($sync) {
            try {
                $this->queue->push($entry->jobFor($slot), 0, $entry->queue, $entry->maxAttempts);
            } catch (Throwable $e) {
                $this->logger->error('Scheduled {target} for {slot} failed: {message}', [
                    'target' => $entry->target(),
                    'slot' => ScheduleEntry::formatSlot($slot),
                    'entry' => $entry->id,
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);

                return false;
            }
        }

        $this->logger->info('Enqueued scheduled {target} for {slot} on queue {queue}.', [
            'target' => $entry->target(),
            'slot' => ScheduleEntry::formatSlot($slot),
            'queue' => $entry->queue,
            'entry' => $entry->id,
        ]);

        return true;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /**
     * The UTC wall-clock literal both stubs' column types store as
     * written, whatever PHP's date.timezone.
     */
    private static function timestamp(int $unixTimestamp): string
    {
        return gmdate('Y-m-d H:i:s', $unixTimestamp);
    }

    /**
     * Asynchronous dispatch sets the flag without interrupting the tick
     * in progress; the loop reads it after each wait.
     */
    private function listenForShutdownSignals(): void
    {
        if (!self::supportsGracefulShutdown()) {
            return;
        }

        \pcntl_async_signals(true);

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            \pcntl_signal($signal, function (): void {
                $this->stop();
            });
        }
    }
}
