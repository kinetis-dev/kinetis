<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures;

/**
 * A class whose constructor its subclasses inherit.
 */
class ConstructedParent
{
    public function __construct(public readonly Counter $counter) {}
}
