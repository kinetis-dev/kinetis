<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;

/** An embeddable property the ORM alone reads, as it does an entity column. */
#[Embeddable]
final class WrittenEmbeddable
{
    private int $amount;

    public function __construct(int $amount)
    {
        $this->amount = $amount;
    }
}
