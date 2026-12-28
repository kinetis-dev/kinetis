<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use InvalidArgumentException;
use Kinetis\Container\RequestScope;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Queue\JobSerializer;
use Kinetis\Queue\QueueWorker;
use Kinetis\Workflow\Exception\LeaseLost;
use Kinetis\Workflow\Exception\NondeterministicWorkflow;
use Kinetis\Workflow\Exception\WorkflowCancelled;
use Kinetis\Workflow\Internal\RunLease;
use Kinetis\Workflow\Internal\Suspension;
use Kinetis\Workflow\Internal\Wire;
use Kinetis\Workflow\Internal\WorkflowStore;
use LogicException;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Throwable;

/**
 * Runs workflow runs in queue workers, and finds the runs no job is
 * coming for. Application-scoped and request-neutral: it holds services
 * and settings, never a run.
 *
 * execute() claims the run under a fresh lease token, resolves the
 * workflow class from the job's request scope, replays run() through a
 * WorkflowContext built for that job alone, and settles the run when
 * run() returns or throws. Every write is fenced on the token, and each
 * checkpoint renews the lease; nothing renews it between checkpoints, so
 * the lease must outlast the longest step.
 */
final readonly class WorkflowEngine
{
    /** The most runs one recover() page reads, and one prune() batch deletes. */
    public const int BATCH = 500;

    private string $owner;

    /**
     * $retryBaseDelaySeconds is the queue worker's
     * QUEUE_RETRY_BASE_DELAY_SECONDS: a step's retries wait
     * QueueWorker::retryDelaySeconds() of it.
     */
    public function __construct(
        private WorkflowStore $store,
        private WorkflowRegistry $registry,
        private LoggerInterface $logger,
        private int $leaseSeconds = 300,
        private int $retryBaseDelaySeconds = 5,
    ) {
        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException("The workflow lease must be at least one second, got {$leaseSeconds}.");
        }

        QueueWorker::assertValidRetryBaseDelay($retryBaseDelaySeconds);
        $this->owner = gethostname() . ':' . getmypid();
    }

    /**
     * Runs one delivery of ExecuteWorkflow. A refused claim returns at
     * once. A lost lease, a park and a nondeterministic replay end the
     * delivery without settling anything further; a failure of the
     * engine's own writes throws, for the queue to retry, and the run
     * stays leased until the lease expires and workflow:recover finds it.
     */
    public function execute(string $runId, RequestScope $scope): void
    {
        $lease = new RunLease($runId, bin2hex(random_bytes(16)));

        if (!$this->store->claim($lease, $this->owner, $this->leaseSeconds)) {
            return;
        }

        $run = $this->store->readRun($runId);

        if ($run === null) {
            return;
        }

        $name = (string) $run['workflow'];
        $class = $this->registry->classFor($name);

        if ($class === null) {
            // A worker deployed without this workflow: the run stays
            // leased until its lease expires, for a worker that has it.
            throw new LogicException("No #[Workflow('{$name}')] class is registered in this worker, which claimed run \"{$runId}\".");
        }

        $context = new WorkflowContext(
            $this->store,
            $lease,
            $this->store->steps($runId),
            (int) $run['cancel_requested'] === 1,
            $this->leaseSeconds,
            $this->retryBaseDelaySeconds,
        );

        $entered = false;

        try {
            $arguments = self::arguments($class, (string) $run['args']);
            /** @var object $workflow */
            $workflow = $scope->get($class);
            $entered = true;
            // Named after the context: the arguments are keyed by parameter.
            $result = new ReflectionMethod($class, 'run')->invokeArgs($workflow, [$context, ...$arguments]);
            $failure = null;
        } catch (Throwable $e) {
            $result = null;
            $failure = $e;
        }

        $halt = $context->halt();

        if ($halt instanceof Suspension || $halt instanceof LeaseLost || $halt instanceof NondeterministicWorkflow) {
            return;
        }

        // Stopped by stopIfCancelled(): cancelled, however run() ended and
        // whatever recorded calls it had still to replay.
        if ($halt instanceof WorkflowCancelled) {
            $this->settle($lease, $name, null, $halt);

            return;
        }

        if ($halt !== null) {
            throw $halt;
        }

        try {
            // A run() that ended short of its recorded calls is not
            // settled by its outcome. One never entered, its arguments or
            // its class failing first, settles with that failure.
            if ($entered && $context->settleIfRecordsUnreached()) {
                return;
            }
        } catch (LeaseLost) {
            return;
        }

        $this->settle($lease, $name, $result, $failure);
    }

    /**
     * Pushes a continuation for every runnable run a claim would accept
     * now: due, with its lease absent or expired. Never trusts that a
     * continuation already exists, so a run already queued may receive a
     * second job, whose claim is refused.
     *
     * @return int the continuations pushed
     */
    public function recover(): int
    {
        $pushed = 0;
        $after = '';

        do {
            $ids = $this->store->claimable($after, self::BATCH);

            foreach ($ids as $id) {
                $this->store->push($id);
                $pushed++;
                $after = $id;
            }
        } while (\count($ids) === self::BATCH);

        return $pushed;
    }

    /**
     * Deletes completed and failed runs settled more than
     * $olderThanSeconds ago, with their steps and signals. A running run
     * is kept whatever its age.
     *
     * @return int the runs deleted
     */
    public function prune(int $olderThanSeconds): int
    {
        if ($olderThanSeconds < 1) {
            throw new InvalidArgumentException("prune() needs an age of at least one second, got {$olderThanSeconds}.");
        }

        $cutoff = $this->store->now() - $olderThanSeconds;
        $deleted = 0;

        do {
            $batch = $this->store->pruneBatch($cutoff, self::BATCH);
            $deleted += $batch;
        } while ($batch === self::BATCH);

        return $deleted;
    }

    /**
     * The stored arguments, restored to run()'s declared parameter types
     * by the queue's job-argument rule.
     *
     * @param class-string $class
     * @return array<string, mixed>
     */
    public static function arguments(string $class, string $json): array
    {
        $args = Wire::decode($json);
        $parameters = \array_slice(new ReflectionMethod($class, 'run')->getParameters(), 1);

        if (!\is_array($args)) {
            throw new InvalidArgumentException("The stored arguments of a {$class} run are not a map.");
        }

        /** @var array<string, mixed> $args */
        self::assertArgumentNames($class, $parameters, $args);

        return JobSerializer::argumentsFromWire($class, $parameters, $args);
    }

    /**
     * Every required parameter present and no key naming none.
     *
     * @param class-string $class
     * @param list<\ReflectionParameter> $parameters
     * @param array<array-key, mixed> $args
     */
    public static function assertArgumentNames(string $class, array $parameters, array $args): void
    {
        $names = [];

        foreach ($parameters as $parameter) {
            $names[$parameter->getName()] = true;

            if (!$parameter->isOptional() && !array_key_exists($parameter->getName(), $args)) {
                throw new InvalidArgumentException("{$class}::run() requires \"\${$parameter->getName()}\", which the arguments do not carry.");
            }
        }

        foreach (array_keys($args) as $key) {
            if (!isset($names[$key])) {
                throw new InvalidArgumentException("The argument \"{$key}\" names no parameter of {$class}::run().");
            }
        }
    }

    private function settle(RunLease $lease, string $name, mixed $result, ?Throwable $failure): void
    {
        $json = null;

        if ($failure === null) {
            try {
                $json = Wire::encode($result, "The result of workflow \"{$name}\"");
            } catch (InvalidArgumentException $e) {
                $failure = $e;
            }
        }

        try {
            $this->store->checkpoint($lease, $this->leaseSeconds, function (SqlTransaction $tx) use ($lease, $json, $failure): void {
                $this->store->settle(
                    $tx,
                    $lease->runId,
                    $failure === null ? WorkflowStore::COMPLETED : WorkflowStore::FAILED,
                    $json,
                    $failure === null ? null : $failure::class,
                    $failure?->getMessage(),
                );
            }, renew: false);
        } catch (LeaseLost) {
            return;
        }

        if ($failure !== null) {
            $this->logger->warning('Workflow "{workflow}" run {run} failed: {message}', [
                'workflow' => $name,
                'run' => $lease->runId,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);
        }
    }
}
