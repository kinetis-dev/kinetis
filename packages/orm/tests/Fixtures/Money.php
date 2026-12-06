<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;

/** An immutable embeddable of two non-nullable columns. */
#[Embeddable]
final readonly class Money
{
    public function __construct(public int $amount, public string $currency) {}
}
