<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

/** Holds a value object, so no queued listener may take it. */
final readonly class OrderAddressed
{
    public function __construct(
        public Address $address,
    ) {}
}
