<?php

declare(strict_types=1);

namespace Kinetis\Orm\Attributes;

use Attribute;

/**
 * Marks an entity property typed with one #[Embeddable] class, nullable or
 * not, whose properties map columns of the entity's own table. Each column
 * is $prefix followed by the embeddable property's column name; $prefix is
 * the property name in snake case and `_` unless named (`price` maps
 * `Money::$amount` to `price_amount`).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Embedded
{
    public function __construct(public ?string $prefix = null) {}
}
