<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures\DuplicateProject;

use Kinetis\Queue\Job;
use Kinetis\Scheduler\Attributes\Schedule;

#[Schedule(everySeconds: 60)]
#[Schedule(everySeconds: 60)]
final readonly class Twice implements Job
{
    public function handle(): void {}
}
