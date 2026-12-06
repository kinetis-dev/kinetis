<?php

declare(strict_types=1);

namespace Kinetis\Orm\Attributes;

use Attribute;

/**
 * Marks a final value class an entity property, or a property of another
 * #[Embeddable] class, can hold through #[Embedded]. Each non-static
 * property of the class maps one column of the entity's table, through a
 * built-in type or a #[Column] converter, or holds a nested #[Embeddable]
 * class through #[Embedded]. No class encloses itself.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Embeddable {}
