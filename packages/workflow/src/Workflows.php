<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use InvalidArgumentException;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Queue\JobSerializer;
use Kinetis\Workflow\Exception\WorkflowNotRunning;
use Kinetis\Workflow\Internal\Wire;
use Kinetis\Workflow\Internal\WorkflowStore;
use ReflectionMethod;

/**
 * Starts, signals, cancels and reads workflow runs from application
 * code. Nothing here runs workflow code: start(), signal() and cancel()
 * write the run's rows and push the job that continues it, and a queue
 * worker runs it.
 *
 * $on writes on a transaction the caller holds, on the workflow tables'
 * database, so the rows and the job commit or roll back with the
 * caller's own writes. It is also how a Fiber that holds a transaction
 * reaches these tables at all: the connection's pool refuses that
 * Fiber's other statements. Without $on, each call commits its own
 * transaction.
 *
 * Application-scoped and request-neutral: it holds services, never a
 * run.
 */
final readonly class Workflows
{
    /** @internal Built by PackageBootstrap, or by tests over their own store. */
    public function __construct(
        private WorkflowStore $store,
        private WorkflowRegistry $registry,
    ) {}

    /**
     * Records a run of the #[Workflow] class $class with $args, run()'s
     * arguments after the context keyed by parameter name, and pushes
     * its first job. The arguments follow the queue's job-argument rule
     * for run()'s declared types.
     *
     * With an $id that a run already has, returns it without pushing and
     * without comparing the arguments, so a repeated start is harmless.
     * Without one, a random id is generated.
     *
     * @param class-string $class
     * @param array<string, mixed> $args
     */
    public function start(string $class, array $args = [], ?string $id = null, ?SqlTransaction $on = null): WorkflowId
    {
        $name = $this->registry->nameOf($class);

        if ($name === null) {
            throw new InvalidArgumentException("{$class} is not a registered #[Workflow] class.");
        }

        $id ??= bin2hex(random_bytes(16));
        Wire::assertRunId($id);

        $parameters = \array_slice(new ReflectionMethod($class, 'run')->getParameters(), 1);
        WorkflowEngine::assertArgumentNames($class, $parameters, $args);
        $wire = JobSerializer::argumentsToWire($class, $parameters, $args);
        $json = Wire::encode($wire, "The arguments of {$class}");

        $this->store->transaction($on, function (SqlTransaction $tx) use ($id, $name, $json): void {
            if ($this->store->insertRun($tx, $id, $name, $json)) {
                $this->store->pushContinuation($tx, $id);
            }
        });

        return new WorkflowId($id);
    }

    /**
     * Buffers a signal for the run and makes it due, so a run waiting in
     * awaitSignal($name) consumes it, and one that waits for it later
     * finds it. Signals of one name are consumed in the order they
     * arrived, each once. $payload must be a JSON value.
     *
     * @param array<array-key, mixed> $payload
     * @throws WorkflowNotRunning for an unknown or settled run
     */
    public function signal(WorkflowId|string $id, string $name, array $payload = [], ?SqlTransaction $on = null): void
    {
        $id = (string) $id;
        Wire::assertName($name, 'A signal name');
        $json = Wire::encode($payload, "The payload of signal \"{$name}\"");

        $this->store->transaction($on, function (SqlTransaction $tx) use ($id, $name, $json): void {
            if ($this->store->lockStatus($tx, $id) !== WorkflowStore::RUNNING) {
                throw new WorkflowNotRunning($id);
            }

            $this->store->wake($tx, $id);
            $this->store->insertSignal($tx, $id, $name, $json);
            $this->store->pushContinuation($tx, $id);
        });
    }

    /**
     * Marks the run cancelled, makes it due and pushes its job: run() sees
     * WorkflowCancelled at its next context call, once, however long it
     * was waiting. Returns false, changing nothing, for an unknown or
     * settled run.
     */
    public function cancel(WorkflowId|string $id, ?SqlTransaction $on = null): bool
    {
        $id = (string) $id;

        return $this->store->transaction($on, function (SqlTransaction $tx) use ($id): bool {
            if ($this->store->lockStatus($tx, $id) !== WorkflowStore::RUNNING) {
                return false;
            }

            $this->store->requestCancel($tx, $id);
            $this->store->pushContinuation($tx, $id);

            return true;
        });
    }

    /**
     * The run as stored now, or null when no run has the id.
     */
    public function status(WorkflowId|string $id): ?WorkflowStatus
    {
        $id = (string) $id;
        $row = $this->store->readRun($id);

        if ($row === null) {
            return null;
        }

        return new WorkflowStatus(
            new WorkflowId($id),
            WorkflowState::from((string) $row['status']),
            $row['result'] === null ? null : Wire::decode((string) $row['result']),
            $row['failure_class'] === null ? null : (string) $row['failure_class'],
            $row['failure_message'] === null ? null : (string) $row['failure_message'],
        );
    }
}
