<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;

/** An immutable embeddable of two non-nullable columns, held inside another embeddable. */
#[Embeddable]
final readonly class Geo
{
    public function __construct(public float $lat, public float $lng) {}
}
