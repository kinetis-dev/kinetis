<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

use Exception;

/**
 * Unwinds run() once the run is parked at a sleep, a signal wait or a
 * step's next attempt. The park is already stored when this is thrown,
 * so the job ends there; workflow code that catches it finds every
 * later context call throwing it again.
 *
 * @internal
 */
final class Suspension extends Exception
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct("Workflow run \"{$runId}\" is waiting; its job ends here.");
    }
}
