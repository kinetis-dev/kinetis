<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Exception;

use RuntimeException;

/**
 * A scheduled command returned a non-zero exit code. Thrown from the
 * job so the queue worker's retry and failed-job paths apply to it.
 */
final class ScheduledCommandFailedException extends RuntimeException
{
    public static function forExitCode(string $command, string $slotAt, int $exitCode): self
    {
        return new self("Scheduled command \"{$command}\" for the {$slotAt} slot exited with code {$exitCode}.");
    }
}
