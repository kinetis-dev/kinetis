<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures\Plan;

use Kinetis\Tests\Container\Fixtures\Counter;

/**
 * Scalar, array, enum and object defaults, and class- and
 * interface-typed parameters the container either supplies or leaves to
 * their default.
 */
final class WithDefaults
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public readonly Counter $counter,
        public readonly int $limit = 10,
        public readonly string $name = 'plan',
        public readonly array $tags = ['a', 'b'],
        public readonly Mode $mode = Mode::Safe,
        public readonly Dependency $dependency = new FirstDependency(),
        public readonly ?Dependency $optional = null,
    ) {}
}
