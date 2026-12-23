<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use LogicException;

/**
 * The workflow code no longer makes the calls its run recorded: call
 * $seq asked for one kind and name where the run had recorded another,
 * or run() ended before reaching a recorded call. The run settles as
 * failed with this exception, before any closure of the changed code
 * runs.
 */
final class NondeterministicWorkflow extends LogicException
{
    public static function unreached(string $runId, int $seq, string $recorded): self
    {
        return new self(
            "Workflow run \"{$runId}\" recorded {$recorded} as call #{$seq}, and the code no longer reaches it. "
            . 'Recorded calls must keep their order, kinds and names; add new calls after them.',
        );
    }

    public static function at(string $runId, int $seq, string $recorded, string $called): self
    {
        return new self(
            "Workflow run \"{$runId}\" recorded {$recorded} as call #{$seq}, and the code now makes {$called} "
            . 'there. Recorded calls must keep their order, kinds and names; add new calls after them.',
        );
    }
}
