<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Closure;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Transient;
use stdClass;

/**
 * An aggregate that records domain events in a transient list, and a
 * transient property of a type no column could hold. Only $id and $status
 * are mapped; the constructor records an event a loaded cart never has.
 */
#[Entity(table: 'carts')]
final class Cart
{
    public int $id;

    public string $status;

    #[Transient]
    public ?Closure $observer = null;

    /** @var list<stdClass> */
    #[Transient]
    private array $pendingEvents = [];

    public function __construct(int $id)
    {
        $this->id = $id;
        $this->status = 'open';
        $this->record('opened');
    }

    public function checkOut(): void
    {
        $this->status = 'checked_out';
        $this->record('checked_out');
    }

    public function record(string $name): void
    {
        $this->pendingEvents[] = (object) ['name' => $name, 'cart' => $this->id];
    }

    /** @return list<stdClass> */
    public function releaseEvents(): array
    {
        $events = $this->pendingEvents;
        $this->pendingEvents = [];

        return $events;
    }
}
