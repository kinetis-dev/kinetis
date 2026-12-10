<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures\Plan;

/**
 * A nullable dependency with no declared default.
 */
final class WithNullableDependency
{
    public function __construct(
        public readonly ?Dependency $dependency,
    ) {}
}
