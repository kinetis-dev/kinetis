<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures;

use Kinetis\Queue\Job;
use RuntimeException;

final readonly class ThrowingJob implements Job
{
    public function handle(Journal $journal): void
    {
        $journal->record('throwing job ran');

        throw new RuntimeException('job failed');
    }
}
