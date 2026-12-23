<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Fixtures;

use Kinetis\Queue\Job;
use Kinetis\Queue\QueuedJob;
use Kinetis\Queue\QueueInterface;

/**
 * A queue that is not a SqlQueue: it only records what was pushed, and
 * when.
 */
final class RecordingQueue implements QueueInterface
{
    /** @var list<array{job: Job, delay: int, queue: string}> */
    public array $pushed = [];

    #[\Override]
    public function push(Job $job, int $delaySeconds = 0, string $queue = 'default', ?int $maxAttempts = null): void
    {
        $this->pushed[] = ['job' => $job, 'delay' => $delaySeconds, 'queue' => $queue];
    }

    #[\Override]
    public function pop(int $timeoutSeconds = 0, array $queues = ['default']): ?QueuedJob
    {
        return null;
    }

    #[\Override]
    public function ack(QueuedJob $job): void {}

    #[\Override]
    public function release(QueuedJob $job, int $delaySeconds = 0): void {}

    #[\Override]
    public function fail(QueuedJob $job): void {}

    #[\Override]
    public function size(string $queue = 'default'): int
    {
        return \count($this->pushed);
    }
}
