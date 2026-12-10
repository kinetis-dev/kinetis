<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures\Plan;

/**
 * A required dependency with no default: an unbound interface fails.
 */
final class WithRequiredDependency
{
    public function __construct(
        public readonly Dependency $dependency,
    ) {}
}
