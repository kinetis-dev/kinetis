<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;

/**
 * One embeddable class held twice, by a required property and a nullable
 * one with its own prefix, and a readonly embedded property without one.
 */
#[Entity(table: 'quotes')]
final class Quote
{
    public function __construct(
        public int $id,
        #[Embedded]
        public Money $price,
        #[Embedded(prefix: '')]
        public readonly Contact $contact,
        #[Embedded(prefix: 'cost_')]
        public ?Money $cost = null,
        public string $note = '',
    ) {}
}
