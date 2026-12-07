<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

/** Scalar constructor arguments only, so a queued listener may take it. */
final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public string $customer,
    ) {}
}
