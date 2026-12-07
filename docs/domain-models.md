# Domain models

````{note}
The example uses three packages outside core: `kinetis/orm` (see
{doc}`orm`), `kinetis/database-bridge` for the transactional event
dispatcher (see {doc}`events`), and `kinetis/queue-sql` for the queued
listener (see {doc}`queue-sql`). Install them separately:

```{code-block} sh
composer require kinetis/orm kinetis/database-bridge kinetis/queue-sql
```
````

An aggregate in Kinetis is an ORM entity that guards its own invariants,
records domain events, and has its events dispatched inside the
transaction that stores it. This page builds one `Order` aggregate and
its read side. Each linked section is the authoritative contract for the
rule it names.

The aggregate's state is stored as its row, and its events are
dispatched, not stored as the record of that state. {doc}`event-sourcing`
stores an aggregate as its events instead.

## Value objects

A typed identifier and a single-column value object each map one column
through a converter:

```{code-block} php
use InvalidArgumentException;
use Kinetis\Orm\Converter;

final readonly class OrderId
{
    public function __construct(public string $value) {}
}

final readonly class Email
{
    public function __construct(public string $value)
    {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Not an email address.');
        }
    }
}

/** @implements Converter<OrderId> */
final class OrderIdConverter implements Converter
{
    public function toDatabase(object $value): string
    {
        /** @var OrderId $value */
        return $value->value;
    }

    public function fromDatabase(int|float|string|bool $value): OrderId
    {
        return new OrderId((string) $value);
    }
}

/** @implements Converter<Email> */
final class EmailConverter implements Converter
{
    public function toDatabase(object $value): string
    {
        /** @var Email $value */
        return $value->value;
    }

    public function fromDatabase(int|float|string|bool $value): Email
    {
        return new Email((string) $value);
    }
}
```

A value of several columns is an embeddable:

```{code-block} php
use Kinetis\Orm\Attributes\Embeddable;

#[Embeddable]
final readonly class Money
{
    public function __construct(public int $amount, public string $currency) {}
}
```

The orm README's
["Value objects"](https://github.com/kinetis-dev/orm#value-objects)
states the converter contract and typed identifiers, and
["Embeddables"](https://github.com/kinetis-dev/orm#embeddables) the
column prefixes, nesting, null rules and queries.

## The aggregate

```{code-block} php
use DateTimeImmutable;
use DomainException;
use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Embedded;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Id;
use Kinetis\Orm\Attributes\Transient;

enum OrderStatus: string
{
    case Placed = 'placed';
    case Shipped = 'shipped';
}

final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public string $customerEmail,
        public int $totalAmount,
        public string $currency,
        public DateTimeImmutable $placedAt,
    ) {}
}

final readonly class OrderShipped
{
    public function __construct(
        public string $orderId,
        public DateTimeImmutable $shippedAt,
    ) {}
}

#[Entity(table: 'orders')]
final class Order
{
    #[Id, Column(converter: OrderIdConverter::class)]
    public readonly OrderId $id;

    #[Column(converter: EmailConverter::class)]
    public readonly Email $customer;

    public readonly DateTimeImmutable $placedAt;

    #[Embedded]
    public private(set) Money $total;

    public private(set) OrderStatus $status;

    public private(set) ?DateTimeImmutable $shippedAt = null;

    /** @var list<object> */
    #[Transient]
    private array $pendingEvents = [];

    private function __construct() {}

    public static function place(OrderId $id, Email $customer, Money $total, DateTimeImmutable $now): self
    {
        if ($total->amount <= 0) {
            throw new DomainException('An order needs a positive total.');
        }

        $order = new self();
        $order->record(new OrderPlaced($id->value, $customer->value, $total->amount, $total->currency, $now));

        return $order;
    }

    public function ship(DateTimeImmutable $now): void
    {
        if ($this->status !== OrderStatus::Placed) {
            throw new DomainException('Only a placed order ships.');
        }

        $this->record(new OrderShipped($this->id->value, $now));
    }

    /** @return list<object> */
    public function releaseEvents(): array
    {
        $events = $this->pendingEvents;
        $this->pendingEvents = [];

        return $events;
    }

    private function record(object $event): void
    {
        $this->pendingEvents[] = $event;
        $this->apply($event);
    }

    private function apply(object $event): void
    {
        if ($event instanceof OrderPlaced) {
            $this->id = new OrderId($event->orderId);
            $this->customer = new Email($event->customerEmail);
            $this->placedAt = $event->placedAt;
            $this->total = new Money($event->totalAmount, $event->currency);
            $this->status = OrderStatus::Placed;
        } elseif ($event instanceof OrderShipped) {
            $this->status = OrderStatus::Shipped;
            $this->shippedAt = $event->shippedAt;
        }
    }
}
```

The `orders` table has the columns `id`, `customer`, `placed_at`,
`total_amount`, `total_currency`, `status` and `shipped_at`.

- **Fields.** A value fixed when the order is placed is `readonly`: the
  identifier, the customer and `placedAt`. A field that changes is
  `public private(set)`: outside code reads it, and only the aggregate's
  own methods write it. The orm README's
  ["Readonly properties"](https://github.com/kinetis-dev/orm#readonly-properties)
  and ["Asymmetric visibility"](https://github.com/kinetis-dev/orm#asymmetric-visibility)
  state what the ORM writes for each.
- **Record, then apply.** Only `apply()` changes state, and it changes it
  from the event alone. A behaviour method such as `place()` or `ship()`
  checks the invariants, builds the event with every value the change
  needs, and passes it to `record()`, which keeps the event in
  `$pendingEvents` and hands it to `apply()`.
- **Readonly fields are set once.** On creation `apply()` sets them. On
  load the ORM hydrates them without running the constructor or
  `apply()`. Each path initializes a readonly field exactly once.
- **Pending events.** `#[Transient]` keeps `$pendingEvents` out of the
  mapping: no load selects it and no flush writes it, so a loaded order
  starts with none. See the orm README's
  ["Transient properties"](https://github.com/kinetis-dev/orm#transient-properties).
- **Events carry primitives.** An event's properties are scalars, arrays,
  backed enums or exactly `DateTimeImmutable`, the values a queued
  listener's job can carry under {doc}`queue`'s
  [wire contract](queue.md#what-a-constructor-argument-can-hold).
  `apply()` wraps them back into value objects. For an event holding an
  `OrderId` or a `Money`, enlisting a queued listener throws
  `UnserializableJobException` from `dispatch()` and the session rolls
  back.

## The application service

The service runs each use case in an ORM transaction session and
dispatches the aggregate's events on that session's transaction:

```{code-block} php
use DateTimeImmutable;
use DomainException;
use Kinetis\DatabaseBridge\TransactionalEventDispatcher;
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\SessionTransaction;

final readonly class OrderService
{
    public function __construct(
        private OrmFactory $orm,
        private TransactionalEventDispatcher $events,
    ) {}

    public function place(Email $customer, Money $total): OrderId
    {
        $id = new OrderId(bin2hex(random_bytes(16)));

        $this->orm->transaction(function (EntityManager $entities, SessionTransaction $tx) use ($id, $customer, $total): void {
            $order = Order::place($id, $customer, $total, new DateTimeImmutable());
            $entities->persist($order);
            $this->dispatch($tx, $order);
            $entities->flush();
        });

        return $id;
    }

    public function ship(OrderId $id): void
    {
        $this->orm->transaction(function (EntityManager $entities, SessionTransaction $tx) use ($id): void {
            $order = $entities->repository(Order::class)
                ->query()
                ->where('id', '=', $id)
                ->lockForUpdate()
                ->first() ?? throw new DomainException('No such order.');

            $order->ship(new DateTimeImmutable());
            $this->dispatch($tx, $order);
            $entities->flush();
        });
    }

    private function dispatch(SessionTransaction $tx, Order $order): void
    {
        foreach ($order->releaseEvents() as $event) {
            $this->events->dispatch($tx, $event);
        }
    }
}
```

`OrmFactory::transaction()` passes the callback the session's manager and
its `SessionTransaction`, and `TransactionalEventDispatcher::dispatch()`
ties each listener to that transaction's outcome. The lock keeps two
concurrent `ship()` calls from both passing the status check. A rollback,
or a `COMMIT` that is not acknowledged, runs and enqueues nothing. The
orm guide's
["Locking rows, or entities and SQL in one transaction"](orm.md#locking-rows-or-entities-and-sql-in-one-transaction)
and the orm README's
["Transaction sessions"](https://github.com/kinetis-dev/orm#transaction-sessions)
state the session contract.

## Listeners

{doc}`events`'
["Dispatching inside a transaction"](events.md#dispatching-inside-a-transaction)
states the paths a listener takes and what happens when one fails. This
example uses two of them.

An in-process listener runs once the transaction committed:

```{code-block} php
use Kinetis\Events\Listener;
use Kinetis\Orm\EntityManager;

final readonly class ConfirmShipment
{
    public function __construct(
        private EntityManager $entities,
        private ShippingNotifier $notifier,
    ) {}

    #[Listener]
    public function onOrderShipped(OrderShipped $event): void
    {
        $order = $this->entities->repository(Order::class)->findOrFail(new OrderId($event->orderId));

        $this->notifier->shipped($order->customer, $order->shippedAt);
    }
}
```

`ShippingNotifier` is an application service. The session closes its
manager and detaches every entity before after-commit work runs, so an
order the session loaded is a plain object by then. A listener that needs
the entity loads it through the request's `EntityManager`, which answers
from its own identity map: a request that loaded the same order through
that manager before the session gets that earlier object back.

A queued listener projects the event into a read table:

```{code-block} php
use DateTimeZone;
use Kinetis\Events\Listener;
use Kinetis\Events\ShouldQueue;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\QueryBuilder\Query;

final readonly class ProjectShippedOrder implements ShouldQueue
{
    public function __construct(private MysqlLink $db) {}

    #[Listener]
    public function onOrderShipped(OrderShipped $event): void
    {
        new Query($this->db)->table('shipped_orders')->upsert(
            [
                'order_id' => $event->orderId,
                'shipped_at' => $event->shippedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ],
            ['order_id'],
            ['shipped_at'],
        );
    }
}
```

With the bound queue a `SqlQueue` on the order's database, the listener's
job row is written on the session's transaction and commits or rolls
back with the order ({doc}`queue-sql`'s
["Enlisting queued listeners"](queue-sql.md#enlisting-queued-listeners)).
A worker runs it after the commit.

## The read side

A query service reads the projection with {doc}`query-builder` into a
row DTO:

```{code-block} php
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\QueryBuilder\Query;

final readonly class ShippedOrderRow
{
    public function __construct(
        public string $orderId,
        public string $shippedAt,
    ) {}
}

final readonly class ShippedOrders
{
    public function __construct(private MysqlLink $db) {}

    /** @return list<ShippedOrderRow> */
    public function since(string $utc): array
    {
        return new Query($this->db)
            ->table('shipped_orders')
            ->selectAs('order_id', 'orderId')
            ->selectAs('shipped_at', 'shippedAt')
            ->where('shipped_at', '>=', $utc)
            ->orderBy('shipped_at')
            ->get(ShippedOrderRow::class);
    }
}
```

A read entity serves the same purpose through the ORM. A readonly class
with an assigned identifier is an entity that is loaded and queried but
never updated:

```{code-block} php
use DateTimeImmutable;
use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Id;

#[Entity(table: 'shipped_orders')]
final readonly class ShippedOrder
{
    #[Id, Column(name: 'order_id')]
    public string $orderId;

    public DateTimeImmutable $shippedAt;
}
```

Delivery is at least once: a worker can run the projection's job again
after it already wrote the row ({doc}`queue`'s
["A job can run more than once"](queue.md#a-job-can-run-more-than-once)).
A projection is therefore idempotent. `ProjectShippedOrder` upserts on
the order's id, so a second run writes the same row.

## What Kinetis does not provide

- **A command bus.** An application service method is the use case:
  the container constructs it with its dependencies, and calling it
  directly gives the same transaction and error handling with no
  dispatch indirection.
- **Mapping files.** The mapping is the attributes on the classes,
  discovered and compiled as {doc}`orm`'s "Entity discovery" describes.
