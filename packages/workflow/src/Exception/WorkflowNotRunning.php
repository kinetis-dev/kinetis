<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use RuntimeException;

/**
 * Workflows::signal() was refused: no run has this id, or the run has
 * already completed or failed.
 */
final class WorkflowNotRunning extends RuntimeException
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct("Workflow run \"{$runId}\" does not exist or has already settled.");
    }
}
