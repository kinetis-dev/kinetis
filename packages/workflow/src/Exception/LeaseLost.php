<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use RuntimeException;

/**
 * A worker's checkpoint was refused because the run is no longer leased
 * to it: its lease expired and another worker claimed the run. Nothing
 * of the refused write was stored; the job that held the lease ends
 * without settling the run.
 */
final class LeaseLost extends RuntimeException
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct("Workflow run \"{$runId}\" is leased to another worker; this worker's write was refused.");
    }
}
