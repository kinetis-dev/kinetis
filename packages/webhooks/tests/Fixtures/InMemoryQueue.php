<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Kinetis\Queue\Job;
use Kinetis\Queue\JobSerializer;
use Kinetis\Queue\QueuedJob;
use Kinetis\Queue\QueueInterface;

/**
 * Stores each job as JobSerializer's wire form, so what a test inspects
 * is what a durable backend would hold, and records every settlement.
 */
final class InMemoryQueue implements QueueInterface
{
    /** @var list<array{class: class-string<Job>, args: array<string, mixed>, attempts: int, maxAttempts: ?int}> */
    public array $pending = [];

    /** @var list<array<string, mixed>> */
    public array $stored = [];

    public int $acked = 0;

    /** @var list<int> */
    public array $releaseDelays = [];

    public int $failed = 0;

    public function push(Job $job, int $delaySeconds = 0, string $queue = 'default', ?int $maxAttempts = null): void
    {
        $serialized = JobSerializer::serialize($job);
        $this->stored[] = $serialized['args'];
        $this->pending[] = [...$serialized, 'attempts' => 0, 'maxAttempts' => $maxAttempts];
    }

    public function pop(int $timeoutSeconds = 0, array $queues = ['default']): ?QueuedJob
    {
        $next = array_shift($this->pending);

        if ($next === null) {
            return null;
        }

        return new QueuedJob($next['class'], $next['args'], $next, 'default', $next['attempts'] + 1, $next['maxAttempts']);
    }

    public function ack(QueuedJob $job): void
    {
        ++$this->acked;
    }

    public function release(QueuedJob $job, int $delaySeconds = 0): void
    {
        $this->releaseDelays[] = $delaySeconds;
        $this->pending[] = ['class' => $job->class, 'args' => $job->args, 'attempts' => $job->attempts, 'maxAttempts' => $job->maxAttempts];
    }

    public function fail(QueuedJob $job): void
    {
        ++$this->failed;
    }

    public function size(string $queue = 'default'): int
    {
        return \count($this->pending);
    }
}
