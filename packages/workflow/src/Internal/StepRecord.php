<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

/**
 * One row of kinetis_workflow_steps. $result is the decoded JSON value,
 * null when the row holds none.
 *
 * @internal
 */
final readonly class StepRecord
{
    public function __construct(
        public int $seq,
        public StepKind $kind,
        public string $name,
        public StepOutcome $outcome,
        public mixed $result,
        public ?string $failureClass,
        public ?string $failureMessage,
        public int $attempts,
        public ?int $wakeAt,
    ) {}
}
