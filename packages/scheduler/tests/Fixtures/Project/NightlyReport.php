<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures\Project;

use Kinetis\Queue\Job;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\Tests\Fixtures\Journal;

#[Schedule(cron: '0 3 * * *', timezone: 'Europe/Berlin', arguments: ['format' => 'pdf'], queue: 'reports', maxAttempts: 3)]
final readonly class NightlyReport implements Job
{
    public function __construct(
        public string $format = 'csv',
        public int $limit = 10,
    ) {}

    public function handle(Journal $journal): void
    {
        $journal->record("report {$this->format} {$this->limit}");
    }
}
