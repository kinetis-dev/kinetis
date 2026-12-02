<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Exception;

use RuntimeException;

/**
 * A ScheduledCommand names an entry the running build does not declare
 * as a command: it was enqueued by a build whose #[Schedule]
 * declarations differ from this one's.
 */
final class UnknownScheduleEntryException extends RuntimeException
{
    public static function forId(string $entryId, string $slotAt): self
    {
        return new self(
            "No scheduled command with entry id \"{$entryId}\" exists in this build, so its {$slotAt} slot cannot run. "
            . 'It was enqueued by a build whose #[Schedule] declarations differ from this one\'s.',
        );
    }
}
