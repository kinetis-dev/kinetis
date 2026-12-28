<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use RuntimeException;

/**
 * Thrown into workflow code, once, at the first context call after
 * Workflows::cancel() marked the run. A run that lets it escape settles
 * as failed; one that catches it and returns completes. Thrown by
 * WorkflowContext::stopIfCancelled() instead, it settles the run as
 * failed however run() ends.
 */
final class WorkflowCancelled extends RuntimeException
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct("Workflow run \"{$runId}\" was cancelled.");
    }
}
