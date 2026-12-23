<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

use Exception;
use Throwable;

/**
 * Carries a transaction() closure's own exception out of the transaction,
 * so it rolls back and is told apart from a failure of the engine's
 * writes.
 *
 * @internal
 */
final class ClosureFailure extends Exception
{
    public function __construct(public readonly Throwable $failure)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }
}
