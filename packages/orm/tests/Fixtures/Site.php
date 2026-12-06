<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;

/** One nesting embeddable held by a required property and a nullable one. */
#[Entity(table: 'sites')]
final class Site
{
    public function __construct(
        public int $id,
        #[Embedded]
        public Address $address,
        #[Embedded]
        public ?Address $mailing = null,
    ) {}
}
