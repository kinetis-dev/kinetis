<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;

/** A readonly embeddable whose properties hydration alone writes. */
#[Embeddable]
final readonly class ReadonlyEmbeddable
{
    public int $amount;

    public string $currency;
}
