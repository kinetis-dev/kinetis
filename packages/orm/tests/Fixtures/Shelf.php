<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;

/** One all-nullable embeddable held by a required property and a nullable one. */
#[Entity(table: 'shelves')]
final class Shelf
{
    public function __construct(
        public int $id,
        #[Embedded]
        public Dimensions $size,
        #[Embedded]
        public ?Dimensions $box = null,
    ) {}
}
