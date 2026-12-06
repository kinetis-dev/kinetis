<?php

declare(strict_types=1);

namespace Kinetis\Orm\Attributes;

use Attribute;

/**
 * Leaves a property out of the mapping: it has no column, is not hydrated,
 * snapshotted or compared on flush, and no query can name it. It declares a
 * default value, which a loaded entity keeps because hydration skips the
 * constructor, and it carries no other `Kinetis\Orm\Attributes` attribute.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Transient {}
