<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

final readonly class OrderShipped
{
    public function __construct(
        public string $orderId,
    ) {}
}
