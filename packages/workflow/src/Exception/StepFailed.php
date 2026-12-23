<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use RuntimeException;

/**
 * Thrown into workflow code where a step() ran out of attempts or a
 * transaction() step threw. The original exception is recorded as its
 * class and its message, bounded to valid UTF-8 of at most 2048 bytes,
 * which is what a replay can give back; the first throw carries the
 * same bounded message, and a replay throws an equal StepFailed at the
 * same call.
 */
final class StepFailed extends RuntimeException
{
    public function __construct(
        public readonly string $step,
        public readonly string $failureClass,
        public readonly string $failureMessage,
    ) {
        parent::__construct("Step \"{$step}\" failed with {$failureClass}: {$failureMessage}");
    }
}
