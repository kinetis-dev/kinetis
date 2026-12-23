<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

/**
 * Where a run stands, as Workflows::status() reads it. $result is what
 * run() returned, for a completed run; $failureClass and $failureMessage
 * describe what escaped run(), for a failed one.
 */
final readonly class WorkflowStatus
{
    public function __construct(
        public WorkflowId $id,
        public WorkflowState $state,
        public mixed $result,
        public ?string $failureClass,
        public ?string $failureMessage,
    ) {}
}
