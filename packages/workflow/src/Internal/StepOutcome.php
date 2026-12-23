<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

/**
 * Pending is a call the run waits at: a sleep, a signal wait or a step
 * between attempts. Only a run's last recorded call can be pending.
 *
 * @internal
 */
enum StepOutcome: string
{
    case Ok = 'ok';
    case Failed = 'failed';
    case Pending = 'pending';
    case Cancelled = 'cancelled';
}
