<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use InvalidArgumentException;

/** A positive integer identifier, typed so no other int can stand in for it. */
final readonly class PurchaseId
{
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new InvalidArgumentException("{$value} is not a purchase id.");
        }
    }
}
