<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;

/** One nesting embeddable whose columns are all nullable, held by a required property and a nullable one. */
#[Entity(table: 'racks')]
final class Rack
{
    public function __construct(
        public int $id,
        #[Embedded]
        public Bay $bay = new Bay(),
        #[Embedded]
        public ?Bay $spare = null,
    ) {}
}
