<?php

declare(strict_types=1);

namespace Kinetis\Orm\Attributes;

use Attribute;

/**
 * Marks a property typed with one #[Embeddable] class, nullable or not, on
 * an entity or on another #[Embeddable] class, whose properties map columns
 * of the entity's own table. Each column is $prefix followed by the
 * embeddable property's column name; $prefix is the property name in snake
 * case and `_` unless named (`price` maps `Money::$amount` to
 * `price_amount`). A nested property's prefix follows the enclosing ones
 * (`address` holding `Address::$geo` maps `Geo::$lat` to
 * `address_geo_lat`).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Embedded
{
    public function __construct(public ?string $prefix = null) {}
}
