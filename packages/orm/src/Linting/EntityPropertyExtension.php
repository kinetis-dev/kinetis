<?php

declare(strict_types=1);

namespace Kinetis\Orm\Linting;

use Kinetis\Orm\Attributes\Embeddable;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Transient;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;

/**
 * `MetadataRegistry::entity()` maps every non-static property of an
 * `#[Entity]` class but a `#[Transient]` one, which the application reads
 * and writes itself and PHPStan checks as usual. The ORM accesses each
 * mapped property through reflection: it reads a column's and a
 * relationship owner's value while planning and flushing, and it writes a
 * hydrated column, a generated identifier, and a loaded relationship.
 * PHPStan sees none of that hidden use, so it reports a plain column or a
 * relationship owner the application only assigns as
 * `property.onlyWritten`. `isAlwaysRead()` is the only extension answer
 * that clears that false positive, so this extension answers that every
 * mapped property is read. Each non-static property of an `#[Embeddable]`
 * class maps a column the same way, so it counts as mapped too.
 *
 * `TooWidePropertyTypeRule` drops a property as soon as an extension
 * answers `isAlwaysRead()`, so a mapped property is exempt from
 * `property.unusedType` too. PHPStan offers no narrower answer.
 *
 * Hydration writes every mapped column of a loaded entity or embeddable,
 * so a mapped readonly property is initialized without a constructor
 * assignment. `isInitialized()` answers so for a readonly property alone,
 * which clears `property.uninitializedReadonly`.
 *
 * Ships under the main autoload, like the framework's linting rules,
 * because it is meant to run against a consumer's entities: their
 * `phpstan.neon` includes this package's `extension.neon`, which
 * `autoload-dev` could never reach. Nothing at runtime references this
 * class, so a production install without PHPStan never autoloads it.
 */
final class EntityPropertyExtension implements ReadWritePropertiesExtension
{
    #[\Override]
    public function isAlwaysRead(ExtendedPropertyReflection $property, string $propertyName): bool
    {
        return self::mapped($property);
    }

    #[\Override]
    public function isAlwaysWritten(ExtendedPropertyReflection $property, string $propertyName): bool
    {
        return false;
    }

    #[\Override]
    public function isInitialized(ExtendedPropertyReflection $property, string $propertyName): bool
    {
        $class = $property->getDeclaringClass();

        return $class->hasNativeProperty($propertyName)
            && $class->getNativeProperty($propertyName)->isReadOnly()
            && self::mapped($property);
    }

    /** Whether `MetadataRegistry::entity()` maps $property, on an entity or an embeddable. */
    private static function mapped(ExtendedPropertyReflection $property): bool
    {
        return !$property->isStatic()
            && !array_any(
                $property->getAttributes(),
                static fn (AttributeReflection $attribute): bool => $attribute->getName() === Transient::class,
            )
            && array_any(
                $property->getDeclaringClass()->getAttributes(),
                static fn (AttributeReflection $attribute): bool => in_array($attribute->getName(), [Entity::class, Embeddable::class], true),
            );
    }
}
