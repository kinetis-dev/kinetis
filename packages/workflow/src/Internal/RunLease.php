<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

/**
 * The claim one job holds on a run: every write it makes is fenced on
 * $token.
 *
 * @internal
 */
final readonly class RunLease
{
    public function __construct(
        public string $runId,
        public string $token,
    ) {}
}
