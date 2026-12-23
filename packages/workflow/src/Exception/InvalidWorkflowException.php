<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use LogicException;
use Throwable;

/**
 * A #[Workflow] declaration the build refuses. Raised while discovery
 * compiles the registry, so `kinetis build` and a development boot fail
 * before any run starts.
 */
final class InvalidWorkflowException extends LogicException
{
    public static function forClass(string $class, string $reason, ?Throwable $previous = null): self
    {
        return new self("#[Workflow] on {$class}: {$reason}", 0, $previous);
    }
}
