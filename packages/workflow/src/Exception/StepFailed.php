<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Exception;

use RuntimeException;

/**
 * Thrown into workflow code where a step() ran out of attempts or a
 * transaction() step threw. The original exception is recorded as its
 * class and message, which is what a replay can give back; a replay
 * throws an equal StepFailed at the same call.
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
