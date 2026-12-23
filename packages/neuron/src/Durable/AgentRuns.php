<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use InvalidArgumentException;
use Kinetis\Container\RequestScope;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Queue\Job;
use Kinetis\Queue\QueueInterface;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Agent\Interrupt\ApprovalTranslator;
use NeuronAI\Agent\Interrupt\ToolResultsRequest;
use NeuronAI\Agent\Interrupt\ToolResultsTranslator;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Interrupt\SleepUntilRequest;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;
use NeuronAI\Workflow\RefusalReason;
use NeuronAI\Workflow\WorkflowEngine;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use Throwable;

/**
 * Durable agent runs: started from a request, executed by queue workers,
 * resumed after an answer, a timer or a crash, and pruned. Application-
 * scoped and request-neutral; it holds services, never a run.
 *
 * A run's workflow ID, and its chat thread, is `agent:` followed by the
 * application's key. Requests only read runs and push jobs: no node runs
 * outside a worker. A worker builds the agent from the job's request
 * scope, gives it the SQL persistence, the serializer, the message store
 * and the lease, runs one segment and drops it.
 *
 * Neuron's run state is the authority for every decision; the
 * {@see RunIndex} only tells the sweeper and prune where to look.
 *
 * {@see onLink()} builds it, with its records, conversation store and
 * index, on one link; the constructor takes the parts for wiring that
 * shares them elsewhere.
 */
final readonly class AgentRuns
{
    public const string PREFIX = 'agent:';

    /** Every job this class pushes may run this many times before the queue gives up on it. */
    public const int MAX_ATTEMPTS = 5;

    /** The most runs one recover() call dispatches, and one prune() query reads. */
    public const int BATCH = 100;

    private WorkflowEngine $engine;

    /**
     * $leaseSeconds bounds how long a dead worker holds a run: keep it
     * above the longest stretch between two commits of a run, such as the
     * slowest provider or tool call.
     */
    public function __construct(
        private SqlPersistence $persistence,
        private AllowListSerializer $serializer,
        private SqlMessageStore $messages,
        private RunIndex $index,
        private QueueInterface $queue,
        private int $leaseSeconds = 300,
    ) {
        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException("AgentRuns needs a lease of at least one second, got {$leaseSeconds}.");
        }

        $this->engine = new WorkflowEngine($persistence, $serializer);
    }

    /**
     * Durable runs on one link, which must be a pool: the records, the
     * conversations and the index in its database, and one
     * AllowListSerializer, decoding Neuron's classes and $allowedClasses,
     * shared by the records and the conversations.
     *
     * @param list<class-string> $allowedClasses
     */
    public static function onLink(
        MysqlLink|PostgresLink $link,
        QueueInterface $queue,
        array $allowedClasses = [],
        int $leaseSeconds = 300,
    ): self {
        $serializer = new AllowListSerializer($allowedClasses);

        return new self(
            new SqlPersistence($link),
            $serializer,
            new SqlMessageStore($link, $serializer),
            new RunIndex($link),
            $queue,
            $leaseSeconds,
        );
    }

    public function workflowId(string $key): string
    {
        return self::PREFIX . $key;
    }

    /**
     * Reserves a run ID, pushes the job that starts the run, and returns
     * the ID. Nothing exists until a worker takes the job.
     *
     * A key holds one run at a time: while a run holds it, whatever its
     * state, the start is refused with Neuron's RunInFlightException.
     * Settle that run first: answer it, abandon() it, or acknowledge() a
     * retained completion. A start that races another past this check is
     * refused by Neuron in the worker, and its job is acknowledged.
     *
     * @param class-string<DurableAgent> $agentClass
     * @param array<array-key, mixed> $input JSON values; DurableAgent::startEventFor() receives them
     */
    public function start(string $agentClass, string $key, array $input = []): string
    {
        $this->assertDurable($agentClass);
        $workflowId = $this->workflowId($key);
        $runId = 'run_' . bin2hex(random_bytes(16));
        $current = $this->engine->inspect($workflowId);

        if ($current !== null) {
            throw new RunInFlightException(
                $workflowId,
                $current->runId,
                $current->status,
                $current->executionAttempt,
                $current->leaseExpiresAt,
                $current->interrupt,
                $runId,
            );
        }

        $this->push(new StartAgentRun($agentClass, $workflowId, $runId, $input));

        return $runId;
    }

    /**
     * The run as Neuron holds it now, or null when none holds the key:
     * not started yet, or ended and released.
     */
    public function inspect(string $key): ?WorkflowRunSnapshot
    {
        return $this->engine->inspect($this->workflowId($key));
    }

    /**
     * Every message of the key's conversation, archived ones included, in
     * order: every run on the key adds to it, and the last message is the
     * latest answer.
     *
     * @return list<\NeuronAI\Chat\Messages\Message>
     */
    public function conversation(string $key): array
    {
        return array_values($this->messages->loadAll($this->workflowId($key)));
    }

    /**
     * Answers the run's pending tool approvals, keyed by tool call ID with
     * 'approve', 'reject', ['reject', reason] or 'cancel'; a worker runs the
     * continuation.
     *
     * @param array<string, mixed> $decisions
     */
    public function submitApprovalDecisions(string $key, array $decisions): void
    {
        [$run, $interrupt] = $this->awaiting($key, ApprovalRequest::class);
        $this->answer($run, new ApprovalTranslator()->translate($decisions, $interrupt));
    }

    /**
     * Delivers the results of the run's deferred tool calls, keyed by tool
     * call ID; a worker runs the continuation.
     *
     * @param array<string, mixed> $results
     */
    public function submitToolResults(string $key, array $results): void
    {
        [$run, $interrupt] = $this->awaiting($key, ToolResultsRequest::class);
        $this->answer($run, new ToolResultsTranslator()->translate($results, $interrupt));
    }

    /**
     * Delivers the event the run waits for; a worker runs the continuation.
     * Once the wait's deadline is due, Neuron would refuse the answer, so the
     * signal is refused here and the sweeper expires the wait.
     *
     * @param array<string, mixed> $payload JSON values
     */
    public function signal(string $key, string $event, array $payload = []): void
    {
        [$run, $interrupt] = $this->awaiting($key, WaitForEventRequest::class);

        if ($interrupt->getEventName() !== $event) {
            throw new InputTranslationException("The run for '{$key}' is not waiting for the event '{$event}'.");
        }

        // The comparison WaitForEventRequest::validate() refuses an answer with.
        $expiresAt = $interrupt->getExpiresAt();
        if ($expiresAt !== null && $expiresAt->getTimestamp() <= time()) {
            throw new InputTranslationException("The wait of the run for '{$key}' for the event '{$event}' has expired.");
        }

        $this->answer($run, $payload);
    }

    /**
     * Discards the run, fenced on the run and attempt read here. Neuron
     * refuses a completed run and a running one under a fresh lease. The
     * conversation stays until prune.
     */
    public function abandon(string $key): bool
    {
        $workflowId = $this->workflowId($key);
        $run = $this->engine->inspect($workflowId);

        if ($run === null) {
            return false;
        }

        $this->engine->abandon($workflowId, $run->runId, $run->executionAttempt);
        $this->index->put($workflowId, RunIndex::ABANDONED, null);

        return true;
    }

    /**
     * Releases a completion retained by
     * `retainCompletionUntilAcknowledged()` once its result is recorded.
     */
    public function acknowledge(string $key, string $runId): void
    {
        $workflowId = $this->workflowId($key);
        $this->engine->acknowledge($workflowId, $runId);
        $this->index->put($workflowId, WorkflowStatus::Completed->value, null);
    }

    /**
     * Runs one job in a queue worker. A refusal that means another worker
     * holds the run, or that the job is obsolete, acknowledges the job; a
     * conflict and every other failure throw, so the queue retries the job
     * under its attempt limit.
     *
     * A continuation whose own segment failed claimed a later attempt
     * before it failed, and every retry of the job still carries the
     * attempt it was pushed with, so each retry is refused as stale. When
     * the run is the same run, failed at an attempt later than the job's,
     * the retry resumes it without input: the answer the failed segment
     * accepted is still on the run, and every step and tool result it
     * recorded is kept. The queue's attempt limit bounds the retries, and
     * Neuron's claim fencing lets one resume win. A late duplicate of an
     * older continuation resumes a run that failed for another reason
     * too.
     *
     * @internal Called by StartAgentRun and ContinueAgentRun.
     */
    public function execute(StartAgentRun|ContinueAgentRun $job, RequestScope $scope): void
    {
        $this->assertDurable($job->agentClass);

        /** @var Agent&DurableAgent $agent */
        $agent = $scope->get($job->agentClass);
        $agent->setPersistence($this->persistence)
            ->setSerializer($this->serializer)
            ->setMessageStore($this->messages)
            ->setLeaseTimeout($this->leaseSeconds)
            ->setThreadId($job->workflowId);

        $request = $job instanceof StartAgentRun
            ? ExecutionRequest::start(
                $agent->startEventFor($job->input),
                runId: $job->runId,
                recoverFailed: true,
                tag: $job->agentClass,
            )
            : ExecutionRequest::resume($job->payload, $job->runId, $job->attempt);

        // Written before the segment, so a worker killed inside it leaves a due row.
        $this->index->put($job->workflowId, WorkflowStatus::Running->value, time() + $this->leaseSeconds);

        try {
            try {
                $agent->run($request);
            } catch (WorkflowRefusedException $refused) {
                $failed = $this->ownFailedAttempt($job, $refused);
                if ($failed === null) {
                    throw $refused;
                }

                $agent->run(ExecutionRequest::resume(null, $failed->runId, $failed->executionAttempt));
            }
        } catch (WorkflowRefusedException $refused) {
            $this->record($job->workflowId);

            if ($refused->reason === RefusalReason::Conflict) {
                throw $refused;
            }

            return;
        } catch (Throwable $failure) {
            $this->record($job->workflowId);

            throw $failure;
        }

        $this->record($job->workflowId);
    }

    /**
     * The run a continuation's failed segment, or a resume of it, left
     * behind: the same run, failed, at an attempt later than the job's.
     */
    private function ownFailedAttempt(StartAgentRun|ContinueAgentRun $job, WorkflowRefusedException $refused): ?WorkflowRunSnapshot
    {
        if (!$job instanceof ContinueAgentRun || $refused->reason !== RefusalReason::StaleAttempt) {
            return null;
        }

        $run = $this->engine->inspect($job->workflowId);

        return $run?->runId === $job->runId
            && $run->status === WorkflowStatus::Failed
            && $run->executionAttempt > $job->attempt
            ? $run
            : null;
    }

    /**
     * Dispatches a continuation for each run whose index row is due and
     * whose state Neuron confirms is due: a running run whose lease has
     * expired, or a suspended one whose timer or event wait has elapsed.
     * With $failed, failed runs too. Rows that disagree with the run are
     * rewritten, and rows of runs that no longer exist are deleted.
     *
     * @return int the continuations dispatched, at most BATCH
     */
    public function recover(bool $failed = false): int
    {
        $ids = $this->index->due(time(), self::BATCH);
        if ($failed && \count($ids) < self::BATCH) {
            $ids = array_values(array_unique([...$ids, ...$this->index->failed(self::BATCH - \count($ids))]));
        }

        $dispatched = 0;
        $this->each($ids, function (string $workflowId) use ($failed, &$dispatched): void {
            $run = $this->engine->inspect($workflowId);

            if ($run === null || !$this->isDurable($run->tag)) {
                $this->index->forget($workflowId);

                return;
            }

            if (!$this->resumable($run, $failed)) {
                $this->put($workflowId, $run);

                return;
            }

            /** @var class-string<DurableAgent> $agentClass */
            $agentClass = $run->tag;
            $this->push(new ContinueAgentRun($agentClass, $workflowId, $run->runId, $run->executionAttempt));
            // Not due again until the continuation has had a lease to run.
            $this->index->put($workflowId, $run->status->value, time() + $this->leaseSeconds);
            $dispatched++;
        });

        return $dispatched;
    }

    /**
     * Rewrites the index row of every durable run Neuron holds, listing
     * the `agent:` partitions page by page. It repairs a lost or stale row,
     * after which recover() finds the run.
     *
     * @return int the runs whose row was written
     */
    public function repair(): int
    {
        $written = 0;
        $this->each($this->persistence->partitions(self::PREFIX), function (string $workflowId) use (&$written): void {
            $run = $this->engine->inspect($workflowId);

            if ($run !== null && $this->isDurable($run->tag)) {
                $this->put($workflowId, $run);
                $written++;
            }
        });

        return $written;
    }

    /**
     * Deletes the completed, failed and abandoned runs whose row was last
     * written more than $olderThanSeconds ago, with their messages and
     * index rows. A running or suspended run is kept whatever its age, and
     * so is one that Neuron refuses to release because it changed since
     * it was read.
     *
     * @return int the runs deleted
     */
    public function prune(int $olderThanSeconds): int
    {
        if ($olderThanSeconds < 1) {
            throw new InvalidArgumentException("prune() needs an age of at least one second, got {$olderThanSeconds}.");
        }

        $cutoff = time() - $olderThanSeconds;
        $deleted = 0;

        do {
            $rows = $this->index->settledBefore($cutoff, self::BATCH);
            $before = $deleted;

            $this->each($rows, function (array $row) use (&$deleted): void {
                /** @var array{workflowId: string, status: string, updatedAt: int} $row */
                if ($this->release($row['workflowId'])) {
                    $this->messages->clear($row['workflowId']);
                    $this->index->forgetIfUnchanged($row['workflowId'], $row['status'], $row['updatedAt']);
                    $deleted++;
                }
            });
        } while (\count($rows) === self::BATCH && $deleted > $before);

        return $deleted;
    }

    /**
     * Frees the workflow ID of a settled run through Neuron's fenced
     * operations, and reports whether nothing holds it afterwards.
     */
    private function release(string $workflowId): bool
    {
        $run = $this->engine->inspect($workflowId);

        if ($run?->status === WorkflowStatus::Running || $run?->status === WorkflowStatus::Suspended) {
            $this->put($workflowId, $run);

            return false;
        }

        try {
            if ($run?->status === WorkflowStatus::Completed) {
                $this->engine->acknowledge($workflowId, $run->runId);
            } elseif ($run !== null) {
                $this->engine->abandon($workflowId, $run->runId, $run->executionAttempt);
            }
        } catch (WorkflowRefusedException) {
            // Changed since it was read, or still in progress: it stays.
            $this->record($workflowId);

            return false;
        }

        // A run started on the key in the meantime keeps the conversation.
        return $this->engine->inspect($workflowId) === null;
    }

    /**
     * @template T
     * @param iterable<T> $items
     * @param \Closure(T): void $action
     */
    private function each(iterable $items, \Closure $action): void
    {
        // One run that cannot be read must not hold the others back.
        $failure = null;
        foreach ($items as $item) {
            try {
                $action($item);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The suspended run of a durable agent and the interruption it waits
     * on, when that is a $class.
     *
     * @template T of InterruptRequest
     * @param class-string<T> $class
     * @return array{WorkflowRunSnapshot, T}
     */
    private function awaiting(string $key, string $class): array
    {
        $run = $this->inspect($key);
        $interrupt = $run?->interrupt;

        if ($run?->status !== WorkflowStatus::Suspended || !$interrupt instanceof $class || !$this->isDurable($run->tag)) {
            throw new InputTranslationException("The run for '{$key}' is not waiting for this input.");
        }

        return [$run, $interrupt];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function answer(WorkflowRunSnapshot $run, array $payload): void
    {
        /** @var class-string<DurableAgent> $agentClass */
        $agentClass = $run->tag;
        $this->push(new ContinueAgentRun($agentClass, $run->workflowId, $run->runId, $run->executionAttempt, $payload));
        $this->put($run->workflowId, $run);
    }

    private function resumable(WorkflowRunSnapshot $run, bool $failed): bool
    {
        $now = time();

        return match ($run->status) {
            WorkflowStatus::Running => $run->leaseExpiresAt !== null && $run->leaseExpiresAt <= $now,
            WorkflowStatus::Suspended => ($due = $this->dueAt($run)) !== null && $due <= $now,
            WorkflowStatus::Failed => $failed,
            WorkflowStatus::Completed => false,
        };
    }

    private function record(string $workflowId): void
    {
        $run = $this->engine->inspect($workflowId);

        if ($run === null) {
            // Released: a completion Neuron did not retain, or an abandoned run.
            $this->index->put($workflowId, WorkflowStatus::Completed->value, null);

            return;
        }

        $this->put($workflowId, $run);
    }

    private function put(string $workflowId, WorkflowRunSnapshot $run): void
    {
        $this->index->put($workflowId, $run->status->value, $this->dueAt($run));
    }

    private function dueAt(WorkflowRunSnapshot $run): ?int
    {
        $interrupt = $run->interrupt;

        return match ($run->status) {
            WorkflowStatus::Running => $run->leaseExpiresAt,
            WorkflowStatus::Suspended => match (true) {
                $interrupt instanceof SleepUntilRequest => $interrupt->getWakeAt()->getTimestamp(),
                $interrupt instanceof WaitForEventRequest => $interrupt->getExpiresAt()?->getTimestamp(),
                default => null,
            },
            default => null,
        };
    }

    private function push(Job $job): void
    {
        $this->queue->push($job, maxAttempts: self::MAX_ATTEMPTS);
    }

    private function assertDurable(string $agentClass): void
    {
        if (!$this->isDurable($agentClass)) {
            throw new InvalidArgumentException("{$agentClass} is not an Agent implementing " . DurableAgent::class . '.');
        }
    }

    /**
     * A tag read back from the store reaches the autoloader only once it
     * is a well-formed class name.
     */
    private function isDurable(?string $class): bool
    {
        return $class !== null
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $class) === 1
            && is_a($class, DurableAgent::class, true)
            && is_a($class, Agent::class, true);
    }
}
