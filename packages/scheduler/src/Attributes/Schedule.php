<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Attributes;

use Attribute;

/**
 * Runs a job or a command on a recurring schedule. On a class that
 * implements Kinetis\Queue\Job, it schedules that job, constructed with
 * $arguments as named constructor arguments; $command must be null. On
 * any other class it names the command to run, with $arguments as the
 * command's argv.
 *
 * Exactly one of $cron (five fields, evaluated in $timezone) or
 * $everySeconds (1 to 86400, aligned to the Unix epoch, always UTC) is
 * given. Every rule is checked when discovery compiles the schedule —
 * see ScheduleRegistry::compile().
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Schedule
{
    /**
     * @param list<string>|array<string, mixed> $arguments argv for a
     *     command, named constructor arguments for a job
     */
    public function __construct(
        public ?string $cron = null,
        public ?int $everySeconds = null,
        public string $timezone = 'UTC',
        public ?string $command = null,
        public array $arguments = [],
        public string $queue = 'default',
        public ?int $maxAttempts = null,
    ) {}
}
