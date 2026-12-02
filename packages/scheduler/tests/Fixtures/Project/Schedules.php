<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Fixtures\Project;

use Kinetis\Scheduler\Attributes\Schedule;

#[Schedule(cron: '*/5 * * * *', command: 'fixture:greet', arguments: ['world'])]
#[Schedule(everySeconds: 30, command: 'fixture:ping', queue: 'maintenance')]
final class Schedules
{
}
