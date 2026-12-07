<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use EventSauce\EventSourcing\AggregateRootId;

final readonly class OrderId implements AggregateRootId
{
    private function __construct(private string $id) {}

    #[\Override]
    public function toString(): string
    {
        return $this->id;
    }

    #[\Override]
    public static function fromString(string $aggregateRootId): static
    {
        return new self($aggregateRootId);
    }
}
