<?php

declare(strict_types=1);

namespace Kinetis\Container;

use ReflectionNamedType;
use ReflectionParameter;
use UnitEnum;

/**
 * One constructor parameter as {@see Autowire} resolves it: the id to
 * ask the container for, whether the type admits null, and where its
 * declared default comes from. It records what to ask for, never the
 * answer, so a binding added or replaced after the first build is the
 * one a later build receives.
 *
 * A default is evaluated where Autowire reaches it, as reflection would
 * evaluate it. One PHP would rebuild identically every time (a scalar,
 * null, an enum case, or an array of those) is kept after that first
 * evaluation; any other, such as `new Clock()`, is evaluated again on
 * each build, so no build shares an object another build received.
 *
 * @internal
 */
final class ParameterPlan
{
    private bool $defaultKept = false;

    private mixed $default = null;

    /**
     * @param ?string $id the class or interface type the container may
     *     supply; null for a builtin, union or intersection type
     * @param ?ReflectionParameter $defaultSource set when the parameter
     *     declares a default
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $id,
        public readonly bool $allowsNull,
        private readonly ?ReflectionParameter $defaultSource,
    ) {}

    public static function fromReflection(ReflectionParameter $parameter): self
    {
        $type = $parameter->getType();

        return new self(
            $parameter->getName(),
            $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null,
            $parameter->allowsNull(),
            $parameter->isDefaultValueAvailable() ? $parameter : null,
        );
    }

    public function hasDefault(): bool
    {
        return $this->defaultSource !== null;
    }

    /**
     * Only called when {@see hasDefault()} is true.
     */
    public function defaultValue(): mixed
    {
        if ($this->defaultKept) {
            return $this->default;
        }

        \assert($this->defaultSource !== null);

        /** @var mixed $value */
        $value = $this->defaultSource->getDefaultValue();

        if (self::isRebuiltIdentically($value)) {
            $this->default = $value;
            $this->defaultKept = true;
        }

        return $value;
    }

    private static function isRebuiltIdentically(mixed $value): bool
    {
        if (is_array($value)) {
            /** @var mixed $element */
            foreach ($value as $element) {
                if (!self::isRebuiltIdentically($element)) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($value) || $value instanceof UnitEnum;
    }
}
