<?php

declare(strict_types=1);

namespace Kinetis\Orm\Attributes;

use Attribute;
use Kinetis\Orm\Converter;

/**
 * Overrides one property's column name, which is otherwise the property
 * name in snake case (`publishedAt` maps to `published_at`), and maps a
 * value-object property through a converter.
 *
 * $converter names a final Kinetis\Orm\Converter class without required
 * constructor parameters. It is admitted only on a property typed with one
 * class, nullable or not, that the ORM does not map itself.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    /**
     * @param class-string<Converter<covariant object>>|null $converter
     */
    public function __construct(
        public ?string $name = null,
        public ?string $converter = null,
    ) {}
}
