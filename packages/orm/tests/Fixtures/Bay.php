<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;
use Kinetis\Orm\Attributes\Embedded;

/** An embeddable holding an all-nullable embeddable by a required property and a nullable one. */
#[Embeddable]
final readonly class Bay
{
    public function __construct(
        #[Embedded]
        public Dimensions $frame = new Dimensions(),
        #[Embedded]
        public ?Dimensions $slot = null,
    ) {}
}
