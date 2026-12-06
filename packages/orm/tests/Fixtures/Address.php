<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embeddable;
use Kinetis\Orm\Attributes\Embedded;

/** An embeddable holding one embeddable class twice: a required one and a nullable one with its own prefix. */
#[Embeddable]
final class Address
{
    public function __construct(
        public string $street,
        #[Embedded]
        public Geo $geo,
        #[Embedded(prefix: 'at_')]
        public ?Geo $pin = null,
    ) {}
}
