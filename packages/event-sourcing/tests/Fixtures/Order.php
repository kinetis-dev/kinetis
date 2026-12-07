<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;

/** @implements AggregateRoot<OrderId> */
final class Order implements AggregateRoot
{
    /** @use AggregateRootBehaviour<OrderId> */
    use AggregateRootBehaviour;

    public string $customer = '';

    public bool $shipped = false;

    public string $street = '';

    /** @var list<string> */
    public array $notes = [];

    public static function place(OrderId $id, string $customer): self
    {
        $order = new self($id);
        $order->recordThat(new OrderPlaced($id->toString(), $customer));

        return $order;
    }

    public function ship(): void
    {
        $this->recordThat(new OrderShipped($this->aggregateRootId->toString()));
    }

    public function address(string $street): void
    {
        $this->recordThat(new OrderAddressed(new Address($street)));
    }

    public function note(string $text): void
    {
        $this->recordThat(new OrderNoted($text));
    }

    private function applyOrderPlaced(OrderPlaced $event): void
    {
        $this->customer = $event->customer;
    }

    private function applyOrderShipped(OrderShipped $event): void
    {
        $this->shipped = true;
    }

    private function applyOrderAddressed(OrderAddressed $event): void
    {
        $this->street = $event->address->street;
    }

    private function applyOrderNoted(OrderNoted $event): void
    {
        $this->notes[] = $event->text();
    }
}
