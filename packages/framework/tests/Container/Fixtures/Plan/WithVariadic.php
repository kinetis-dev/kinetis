<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures\Plan;

use Kinetis\Tests\Container\Fixtures\Counter;

final class WithVariadic
{
    /** @var list<Counter> */
    public readonly array $counters;

    public function __construct(Counter ...$counters)
    {
        $this->counters = array_values($counters);
    }
}
