<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

use Stringable;

/**
 * A run's id, as Workflows::start() returns it.
 */
final readonly class WorkflowId implements Stringable
{
    public function __construct(
        public string $value,
    ) {}

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }
}
