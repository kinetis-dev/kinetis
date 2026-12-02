<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Console;

use DateTimeImmutable;
use DateTimeZone;
use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\ScheduleRegistry;

/**
 * Prints every compiled #[Schedule] entry with its next due time, in the
 * entry's own timezone. Reads only the compiled registry, so it needs no
 * database or queue.
 */
final readonly class ListCommand
{
    public function __construct(
        private ScheduleRegistry $registry,
        private Output $output,
    ) {}

    #[Command('schedule:list', description: 'List the #[Schedule] entries and when each is next due.')]
    public function run(): int
    {
        $entries = $this->registry->entries();

        if ($entries === []) {
            $this->output->line('No #[Schedule] entries.');

            return 0;
        }

        $now = time();

        $this->output->table(
            ['ID', 'Target', 'Schedule', 'Timezone', 'Next due'],
            array_map(
                static fn (ScheduleEntry $entry): array => [
                    $entry->id,
                    $entry->target(),
                    $entry->expression(),
                    $entry->timezone,
                    new DateTimeImmutable('@' . $entry->nextSlotAfter($now))
                        ->setTimezone(new DateTimeZone($entry->timezone))
                        ->format(DATE_RFC3339),
                ],
                $entries,
            ),
        );

        return 0;
    }
}
