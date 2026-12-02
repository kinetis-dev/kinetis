<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures;

use Closure;
use Kinetis\Queue\Job;
use Kinetis\Queue\JobSerializer;
use Kinetis\Queue\QueueContract;
use Kinetis\Queue\QueuedJob;
use Kinetis\Queue\QueueInterface;
use Throwable;

/**
 * A durable-queue stand-in: push() serializes the job the way a backend
 * does and keeps it for pop(); settlements are recorded. $onPush runs
 * after each push, which is how a test advances its clock or stops the
 * scheduler at a known point.
 */
final class InMemoryQueue implements QueueInterface
{
    /** @var list<array{job: Job, queue: string, maxAttempts: ?int}> */
    public array $pushed = [];

    /** @var list<string> */
    public array $settled = [];

    public ?Throwable $failPushWith = null;

    /** @var ?Closure(Job): void */
    public ?Closure $onPush = null;

    public function __construct(
        private readonly Journal $journal = new Journal(),
    ) {}

    #[\Override]
    public function push(Job $job, int $delaySeconds = 0, string $queue = 'default', ?int $maxAttempts = null): void
    {
        QueueContract::assertValidPushArguments($delaySeconds, $queue, $maxAttempts);
        $this->journal->record('push ' . $job::class);

        if ($this->failPushWith !== null) {
            throw $this->failPushWith;
        }

        JobSerializer::serialize($job);
        $this->pushed[] = ['job' => $job, 'queue' => $queue, 'maxAttempts' => $maxAttempts];

        if ($this->onPush !== null) {
            ($this->onPush)($job);
        }
    }

    #[\Override]
    public function pop(int $timeoutSeconds = 0, array $queues = ['default']): ?QueuedJob
    {
        $next = array_shift($this->pushed);

        if ($next === null) {
            return null;
        }

        $serialized = JobSerializer::serialize($next['job']);

        return new QueuedJob($serialized['class'], $serialized['args'], 'handle', $next['queue'], 1, $next['maxAttempts']);
    }

    #[\Override]
    public function ack(QueuedJob $job): void
    {
        $this->settled[] = 'ack';
    }

    #[\Override]
    public function release(QueuedJob $job, int $delaySeconds = 0): void
    {
        $this->settled[] = 'release';
    }

    #[\Override]
    public function fail(QueuedJob $job): void
    {
        $this->settled[] = 'fail';
    }

    #[\Override]
    public function size(string $queue = 'default'): int
    {
        return \count($this->pushed);
    }
}
