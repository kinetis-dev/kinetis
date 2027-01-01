<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Queue\QueueWorker;
use Kinetis\Workflow\Exception\NondeterministicWorkflow;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Internal\ClosureFailure;
use Kinetis\Workflow\Internal\RunLease;
use Kinetis\Workflow\Internal\StepKind;
use Kinetis\Workflow\Internal\StepOutcome;
use Kinetis\Workflow\Internal\StepRecord;
use Kinetis\Workflow\Internal\Suspension;
use Kinetis\Workflow\Internal\Wire;
use Kinetis\Workflow\Internal\WorkflowStore;
use LogicException;
use Throwable;

/**
 * What a workflow's run() calls for everything that must survive a
 * restart. One context exists per job and run; nothing of it outlives
 * the job.
 *
 * Every call takes the next position in the run. A position the run has
 * recorded is replayed: its recorded value is returned or its recorded
 * failure thrown, and its closure does not run. A recorded position the
 * code now fills with another kind of call or another name settles the
 * run as failed with NondeterministicWorkflow, before any closure of the
 * changed code runs. The first unrecorded position runs live, and each
 * live call is checkpointed before the next one starts.
 *
 * Calls run on the job's own Fiber. A call inside a step() or
 * transaction() closure throws LogicException.
 *
 * Once the run parks at a wait, loses its lease, settles, or stops at
 * stopIfCancelled(), the call that found it throws, and so does every
 * later call: run() must let that exception propagate.
 */
final class WorkflowContext
{
    private int $next = 0;

    private ?int $current = null;

    private ?Throwable $halt = null;

    private bool $cancelDelivered = false;

    /**
     * @param array<int, StepRecord> $records keyed by seq
     *
     * @internal Built by WorkflowEngine for one job.
     */
    public function __construct(
        private readonly WorkflowStore $store,
        private readonly RunLease $lease,
        private readonly array $records,
        private bool $cancelRequested,
        private readonly int $leaseSeconds,
        private readonly int $retryBaseDelaySeconds,
    ) {}

    /**
     * Runs $fn once and records its result, a JSON value. A throw is
     * retried, up to $maxAttempts in all, after the queue worker's retry
     * delays; the last failure is recorded and thrown here as StepFailed.
     *
     * At least once: a worker that dies after $fn and before the record
     * leaves the step to run again. Use stepKey() as the idempotency key
     * of an external call.
     *
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    public function step(string $name, Closure $fn, int $maxAttempts = 1): mixed
    {
        Wire::assertName($name, 'A step name');

        if ($maxAttempts < 1) {
            throw new InvalidArgumentException("maxAttempts must be at least 1, got {$maxAttempts}.");
        }

        [$seq, $record] = $this->enter(StepKind::Step, $name);

        if ($record !== null && $record->outcome !== StepOutcome::Pending) {
            return $this->replay($record);
        }

        if ($record?->wakeAt !== null && $record->wakeAt > $this->store->now()) {
            $this->park($seq, StepKind::Step, $name, $record, $record->wakeAt);
        }

        $attempts = ($record->attempts ?? 0) + 1;
        $this->current = $seq;

        try {
            $value = $fn();
            $json = Wire::encode($value, "Step \"{$name}\"'s result");
        } catch (Throwable $failure) {
            $this->current = null;

            $this->stepFailed($seq, $name, $record, $attempts, $maxAttempts, $failure);
        }

        $this->current = null;
        $this->write(function (SqlTransaction $tx) use ($seq, $name, $record, $json, $attempts): void {
            $this->store->recordStep($tx, $this->lease->runId, $seq, StepKind::Step, $name, StepOutcome::Ok, $record !== null, $json, attempts: $attempts);
        });

        /** @var T */
        return $value;
    }

    /**
     * Runs $fn in a transaction on the workflow tables' database and
     * records its result, a JSON value, in the same transaction: writes
     * made through the transaction $fn receives commit exactly once
     * with the record, or not at all. A throw rolls them back, is
     * recorded, and is thrown here as StepFailed; it is not retried.
     *
     * $fn must use the transaction it receives for every statement on
     * that database: this Fiber holds it, and the connection's pool
     * refuses the Fiber's other statements.
     *
     * @template T
     * @param Closure(SqlTransaction): T $fn
     * @return T
     */
    public function transaction(string $name, Closure $fn): mixed
    {
        Wire::assertName($name, 'A step name');
        [$seq, $record] = $this->enter(StepKind::Transaction, $name);

        if ($record !== null) {
            return $this->replay($record);
        }

        $this->current = $seq;

        try {
            /** @var T */
            return $this->write(function (SqlTransaction $tx) use ($seq, $name, $fn): mixed {
                try {
                    $value = $fn($tx);
                    $json = Wire::encode($value, "Step \"{$name}\"'s result");
                } catch (Throwable $failure) {
                    throw new ClosureFailure($failure);
                }

                $this->store->recordStep($tx, $this->lease->runId, $seq, StepKind::Transaction, $name, StepOutcome::Ok, false, $json, attempts: 1);

                return $value;
            });
        } catch (ClosureFailure $closure) {
            $this->current = null;
            $class = $closure->failure::class;
            // Bounded once, so the live throw carries what a replay reads back.
            $message = Wire::failureMessage($closure->failure->getMessage());
            $this->write(function (SqlTransaction $tx) use ($seq, $name, $class, $message): void {
                $this->store->recordStep($tx, $this->lease->runId, $seq, StepKind::Transaction, $name, StepOutcome::Failed, false, null, $class, $message, 1);
            });

            throw new StepFailed($name, $class, $message);
        } finally {
            $this->current = null;
        }
    }

    /**
     * Parks the run until $until, or for $for from the first time this
     * call ran. The run resumes no earlier than that second.
     */
    public function sleep(DateInterval|DateTimeImmutable $until): void
    {
        [$seq, $record] = $this->enter(StepKind::Sleep, '');

        if ($record !== null && $record->outcome === StepOutcome::Ok) {
            return;
        }

        $wakeAt = $record->wakeAt ?? ($until instanceof DateInterval
            ? Wire::after($this->store->clock(), $until)
            : Wire::ceilSeconds($until));

        if ($wakeAt > $this->store->now()) {
            $this->park($seq, StepKind::Sleep, '', $record, $wakeAt);
        }

        $this->write(function (SqlTransaction $tx) use ($seq, $record, $wakeAt): void {
            $this->store->recordStep($tx, $this->lease->runId, $seq, StepKind::Sleep, '', StepOutcome::Ok, $record !== null, wakeAt: $wakeAt);
        });
    }

    /**
     * Returns the payload of the oldest signal of $name sent to this run
     * and not yet consumed, waiting for one when none is buffered; null
     * once $timeout from the first time this call ran has passed.
     *
     * @return ?array<array-key, mixed>
     */
    public function awaitSignal(string $name, ?DateInterval $timeout = null): ?array
    {
        Wire::assertName($name, 'A signal name');
        [$seq, $record] = $this->enter(StepKind::Signal, $name);

        if ($record !== null && $record->outcome === StepOutcome::Ok) {
            /** @var ?array<array-key, mixed> */
            return $record->result;
        }

        $deadline = $record?->wakeAt;

        if ($record === null && $timeout !== null) {
            $deadline = Wire::after($this->store->clock(), $timeout);
        }
        $exists = $record !== null;

        $outcome = $this->write(function (SqlTransaction $tx, bool $cancel) use ($seq, $name, $deadline, $exists): array {
            if ($cancel && !$this->cancelDelivered) {
                return ['cancel', null];
            }

            $runId = $this->lease->runId;
            $signal = $this->store->nextSignal($tx, $runId, $name);

            if ($signal !== null) {
                $this->store->consumeSignal($tx, $signal[0], $seq);
                $this->store->recordStep($tx, $runId, $seq, StepKind::Signal, $name, StepOutcome::Ok, $exists, $signal[1], wakeAt: $deadline);

                /** @var array<array-key, mixed> $payload */
                $payload = Wire::decode($signal[1]);

                return ['signal', $payload];
            }

            if ($deadline !== null && $deadline <= $this->store->now()) {
                $this->store->recordStep($tx, $runId, $seq, StepKind::Signal, $name, StepOutcome::Ok, $exists, 'null', wakeAt: $deadline);

                return ['timeout', null];
            }

            if (!$exists) {
                $this->store->recordStep($tx, $runId, $seq, StepKind::Signal, $name, StepOutcome::Pending, false, wakeAt: $deadline);
            }

            $this->store->park($tx, $runId, $deadline);

            return ['parked', null];
        });

        return match ($outcome[0]) {
            'signal', 'timeout' => $outcome[1],
            'cancel' => $this->deliverCancellation($seq, StepKind::Signal, $name, $exists),
            default => $this->suspend(),
        };
    }

    /**
     * The current time, recorded: a replay returns the time the first
     * run read, in UTC with microseconds.
     */
    public function now(): DateTimeImmutable
    {
        [$seq, $record] = $this->enter(StepKind::Now, '');

        if ($record !== null) {
            if (!\is_string($record->result)) {
                throw new LogicException("Run \"{$this->lease->runId}\" recorded a now() step at {$seq} without a time.");
            }

            return new DateTimeImmutable($record->result);
        }

        $now = $this->store->clock()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $json = Wire::encode($now, 'now()');

        $this->write(function (SqlTransaction $tx) use ($seq, $json): void {
            $this->store->recordStep($tx, $this->lease->runId, $seq, StepKind::Now, '', StepOutcome::Ok, false, $json);
        });

        // Parsed from the recorded text, as a replay parses it.
        return new DateTimeImmutable($now);
    }

    /**
     * Stops the run when its cancellation has been requested: throws
     * WorkflowCancelled, and the run settles as cancelled wherever it is,
     * even before it has replayed its recorded calls. Otherwise returns.
     * One read of the run's row, and nothing recorded, so work that
     * makes no context call for a long time can call it often.
     *
     * The stop is final, unlike the cancellation a context call
     * delivers: every later call throws it again, and the run settles as
     * cancelled however run() ends. A run that catches a delivered
     * cancellation to clean up does not call this.
     */
    public function stopIfCancelled(): void
    {
        if ($this->halt !== null) {
            throw $this->halt;
        }

        if ($this->current !== null) {
            throw new LogicException('stopIfCancelled() cannot run inside a step() or transaction() closure.');
        }

        if (!$this->cancelRequested && !$this->store->cancelRequested($this->lease->runId)) {
            return;
        }

        $this->cancelRequested = true;
        $this->halt = new WorkflowCancelled($this->lease->runId);

        throw $this->halt;
    }

    /**
     * The run id and the position of the step whose closure is running,
     * as `<run id>:<position>`: the same on every attempt and every
     * replay of that step, and different for every other step. Only
     * inside a step() or transaction() closure.
     */
    public function stepKey(): string
    {
        if ($this->current === null) {
            throw new LogicException('stepKey() names the step whose closure is running; call it inside a step() or transaction() closure.');
        }

        return "{$this->lease->runId}:{$this->current}";
    }

    /**
     * Why the run stopped short of returning, when it did: a Suspension,
     * a LeaseLost, a NondeterministicWorkflow it was settled with, the
     * WorkflowCancelled stopIfCancelled() stopped it with, or a failure of
     * the engine's own writes.
     *
     * @internal Read by WorkflowEngine once run() returns or throws.
     */
    public function halt(): ?Throwable
    {
        return $this->halt;
    }

    /**
     * Settles the run as failed with NondeterministicWorkflow when run()
     * ended, returning or throwing, before reaching every recorded call,
     * and reports whether it did. The first unreached call is named.
     *
     * @internal Called by WorkflowEngine before it settles a run that did not halt.
     */
    public function settleIfRecordsUnreached(): bool
    {
        $record = $this->records[$this->next] ?? null;

        if ($record === null) {
            return false;
        }

        $this->settleNondeterministic(
            NondeterministicWorkflow::unreached($this->lease->runId, $record->seq, $record->kind->describe($record->name)),
        );

        return true;
    }

    /**
     * Records $mismatch as the run's failure, fenced on the lease, and
     * halts the context on it.
     */
    private function settleNondeterministic(NondeterministicWorkflow $mismatch): void
    {
        $this->write(function (SqlTransaction $tx) use ($mismatch): void {
            $this->store->settle($tx, $this->lease->runId, WorkflowStore::FAILED, null, $mismatch::class, $mismatch->getMessage());
        }, renew: false);
        $this->halt = $mismatch;
    }

    /**
     * Opens the next position: refuses a halted or nested call, settles a
     * mismatch with the recorded call, replays a recorded cancellation,
     * and delivers a requested one at a live position.
     *
     * @return array{int, ?StepRecord}
     */
    private function enter(StepKind $kind, string $name): array
    {
        if ($this->halt !== null) {
            throw $this->halt;
        }

        if ($this->current !== null) {
            throw new LogicException('A workflow context call cannot run inside a step() or transaction() closure.');
        }

        $seq = $this->next++;
        $record = $this->records[$seq] ?? null;

        if ($record !== null && ($record->kind !== $kind || $record->name !== $name)) {
            $mismatch = NondeterministicWorkflow::at($this->lease->runId, $seq, $record->kind->describe($record->name), $kind->describe($name));
            $this->settleNondeterministic($mismatch);

            throw $mismatch;
        }

        if ($record?->outcome === StepOutcome::Cancelled) {
            $this->cancelDelivered = true;

            throw new WorkflowCancelled($this->lease->runId);
        }

        $live = $record === null || $record->outcome === StepOutcome::Pending;

        if ($live && $this->cancelRequested && !$this->cancelDelivered) {
            $this->deliverCancellation($seq, $kind, $name, $record !== null);
        }

        return [$seq, $record];
    }

    private function replay(StepRecord $record): mixed
    {
        if ($record->outcome === StepOutcome::Failed) {
            throw new StepFailed($record->name, (string) $record->failureClass, (string) $record->failureMessage);
        }

        return $record->result;
    }

    private function stepFailed(int $seq, string $name, ?StepRecord $record, int $attempts, int $maxAttempts, Throwable $failure): never
    {
        $runId = $this->lease->runId;
        $class = $failure::class;
        // Bounded once, so the live throw carries what a replay reads back.
        $message = Wire::failureMessage($failure->getMessage());

        if ($attempts < $maxAttempts) {
            $wakeAt = $this->store->now() + QueueWorker::retryDelaySeconds($this->retryBaseDelaySeconds, $attempts);
            $parked = $this->write(function (SqlTransaction $tx, bool $cancel) use ($runId, $seq, $name, $record, $class, $message, $attempts, $wakeAt): bool {
                if ($cancel && !$this->cancelDelivered) {
                    return false;
                }

                $this->store->recordStep($tx, $runId, $seq, StepKind::Step, $name, StepOutcome::Pending, $record !== null, null, $class, $message, $attempts, $wakeAt);
                $this->store->park($tx, $runId, $wakeAt);

                return true;
            }, renew: false);

            if ($parked) {
                $this->suspend();
            }

            $this->deliverCancellation($seq, StepKind::Step, $name, $record !== null);
        }

        $this->write(function (SqlTransaction $tx) use ($runId, $seq, $name, $record, $class, $message, $attempts): void {
            $this->store->recordStep($tx, $runId, $seq, StepKind::Step, $name, StepOutcome::Failed, $record !== null, null, $class, $message, $attempts);
        });

        throw new StepFailed($name, $class, $message);
    }

    /**
     * Parks the run at a pending position until $wakeAt, unless
     * cancellation has been requested, which is delivered here instead.
     */
    private function park(int $seq, StepKind $kind, string $name, ?StepRecord $record, int $wakeAt): never
    {
        $parked = $this->write(function (SqlTransaction $tx, bool $cancel) use ($seq, $kind, $name, $record, $wakeAt): bool {
            if ($cancel && !$this->cancelDelivered) {
                return false;
            }

            if ($record === null) {
                $this->store->recordStep($tx, $this->lease->runId, $seq, $kind, $name, StepOutcome::Pending, false, wakeAt: $wakeAt);
            }

            $this->store->park($tx, $this->lease->runId, $wakeAt);

            return true;
        }, renew: false);

        if ($parked) {
            $this->suspend();
        }

        $this->deliverCancellation($seq, $kind, $name, $record !== null);
    }

    private function deliverCancellation(int $seq, StepKind $kind, string $name, bool $exists): never
    {
        $this->write(function (SqlTransaction $tx) use ($seq, $kind, $name, $exists): void {
            $this->store->recordStep($tx, $this->lease->runId, $seq, $kind, $name, StepOutcome::Cancelled, $exists);
        });
        $this->cancelDelivered = true;

        throw new WorkflowCancelled($this->lease->runId);
    }

    private function suspend(): never
    {
        $this->halt = new Suspension($this->lease->runId);

        throw $this->halt;
    }

    /**
     * One checkpoint transaction. Any failure of it halts the context:
     * the run's state is no longer known to this job.
     *
     * @template T
     * @param Closure(SqlTransaction, bool): T $work
     * @return T
     */
    private function write(Closure $work, bool $renew = true): mixed
    {
        try {
            return $this->store->checkpoint($this->lease, $this->leaseSeconds, function (SqlTransaction $tx, bool $cancel) use ($work): mixed {
                $this->cancelRequested = $this->cancelRequested || $cancel;

                return $work($tx, $cancel);
            }, $renew);
        } catch (ClosureFailure $closure) {
            throw $closure;
        } catch (Throwable $e) {
            $this->halt = $e;

            throw $e;
        }
    }
}
