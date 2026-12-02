<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Exception;

use LogicException;
use Throwable;

/**
 * A #[Schedule] declaration the build refuses. Raised while discovery
 * compiles the schedule, so `kinetis build` and a development boot fail
 * before any scheduler runs.
 */
final class InvalidScheduleException extends LogicException
{
    public static function forClass(string $class, string $reason, ?Throwable $previous = null): self
    {
        return new self("#[Schedule] on {$class}: {$reason}", 0, $previous);
    }
}
