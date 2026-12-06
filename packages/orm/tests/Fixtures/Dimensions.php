<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;

/** An embeddable whose columns are all nullable. */
#[Embeddable]
final readonly class Dimensions
{
    public function __construct(public ?int $width = null, public ?int $height = null) {}
}
