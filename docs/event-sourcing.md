# Event sourcing

`kinetis/event-sourcing` stores an aggregate as the events that produced
it. It builds on the EventSauce library: aggregates, events, serializers
and upcasters are EventSauce's own types, and this package supplies the
storage on {doc}`persistence`'s non-blocking SQL clients and the dispatch
of every stored event to Kinetis listeners in the same transaction.

{doc}`domain-models` stores an aggregate's state as its row and
dispatches its events. Event sourcing stores the events instead and
rebuilds the state from them on every load. Choose it when the history is
the record the business needs; otherwise the row is simpler.

## Install and create the table

```sh
composer require kinetis/event-sourcing
```

The package needs `kinetis/database-bridge`'s default connection
({doc}`persistence`) and one table, `kinetis_events`. Copy the stub for your
database into `migrations/` with a timestamp prefix and run
`vendor/bin/kinetis migrate` ({doc}`migrations`):

```sh
cp vendor/kinetis/event-sourcing/resources/migrations/create_kinetis_events_table.pgsql.php.stub \
   migrations/20261207120000_create_kinetis_events_table.php
```

The MySQL and MariaDB stub is `create_kinetis_events_table.mysql.php.stub`.

| Column | Holds |
| --- | --- |
| `id` | The insertion position, used by `paginate()`. |
| `aggregate_type` | The aggregate class, as the class name inflector writes it. |
| `aggregate_root_id` | `AggregateRootId::toString()`, compared byte for byte. |
| `version` | The aggregate's version after the event, from 1. |
| `payload` | The serialized message: its headers and the event's payload, as JSON text. |

A unique key on `(aggregate_type, aggregate_root_id, version)` decides
concurrent appends and serves every stream read. On MySQL and MariaDB the
two identity columns are `VARBINARY`, so ids differing only by trailing
spaces or letter case stay separate streams. The table is append-only:
nothing in the package updates or deletes a row.

## An aggregate

An aggregate is an EventSauce aggregate root. Its id implements
`AggregateRootId`, it records events through `recordThat()`, and it
applies each one in an `apply<EventClass>()` method, on recording and on
every load:

```{code-block} php
use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;

/** @implements AggregateRoot<OrderId> */
final class Order implements AggregateRoot
{
    /** @use AggregateRootBehaviour<OrderId> */
    use AggregateRootBehaviour;

    private bool $shipped = false;

    public static function place(OrderId $id, string $customer): self
    {
        $order = new self($id);
        $order->recordThat(new OrderPlaced($id->toString(), $customer));

        return $order;
    }

    public function ship(): void
    {
        if (!$this->shipped) {
            $this->recordThat(new OrderShipped($this->aggregateRootId()->toString()));
        }
    }

    private function applyOrderPlaced(OrderPlaced $event): void {}

    private function applyOrderShipped(OrderShipped $event): void
    {
        $this->shipped = true;
    }
}
```

`OrderId` is an application value object implementing `toString()` and
`fromString()`. `OrderPlaced` and `OrderShipped` are plain readonly
classes whose public constructor properties are their payload.

## Persisting and retrieving

Inject `Kinetis\EventSourcing\AggregateRepositories`, the request-scoped
entry point, and ask it for the repository of an aggregate class:

```{code-block} php
use Kinetis\EventSourcing\AggregateRepositories;

final readonly class PlaceOrder
{
    public function __construct(private AggregateRepositories $repositories) {}

    public function __invoke(OrderId $id, string $customer): void
    {
        $orders = $this->repositories->for(Order::class);
        $order = Order::place($id, $customer);
        $orders->persist($order); // one transaction: append + dispatch
    }
}
```

`for()` returns an `EventSourcedRepository`, EventSauce's
`AggregateRootRepository` for that class. `retrieve($id)` reads the
stream and rebuilds the aggregate; an id with no events returns a new
aggregate at version 0. `persist($aggregate)` takes the events the
aggregate recorded since it was loaded, and does nothing when there are
none. Otherwise it opens a transaction through the request's
`TransactionGuard`, appends every event in one `INSERT`, dispatches each
event, and commits.

### Inside your own transaction

Pass the transaction as `on:` and the repository reads and writes on it.
It never commits, rolls back or keeps the transaction; its owner does:

```{code-block} php
use Kinetis\Persistence\Contract\SqlTransaction;

$this->transactions->transaction($this->db, function (SqlTransaction $tx) use ($id): void {
    $orders = $this->repositories->for(Order::class, on: $tx);
    $order = $orders->retrieve($id);   // reads on $tx
    $order->ship();
    $orders->persist($order);          // appends and dispatches on $tx; never commits
    $tx->execute('INSERT INTO shipments (order_id) VALUES (?)', [$id->toString()]);
});
```

`$this->transactions` is the request's `TransactionGuard`, `$this->db`
the default link and `shipments` an application table. An {doc}`orm` session's `SessionTransaction` works the
same way, so entity rows and events commit or roll back together.
`Shipment` is an application entity:

```{code-block} php
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\SessionTransaction;

$this->orm->transaction(function (EntityManager $entities, SessionTransaction $tx) use ($id): void {
    $orders = $this->repositories->for(Order::class, on: $tx);
    $order = $orders->retrieve($id);
    $order->ship();
    $orders->persist($order);
    $entities->persist(Shipment::of($id->toString()));
    $entities->flush();
});
```

A Fiber that holds a transaction is refused statements on the client's
pool ({doc}`orm`'s "Locking rows, or entities and SQL in one
transaction"). Inside a transaction, always call `for()` with `on:`: a
repository from `for(Order::class)` would read on the pool and fail.

## Concurrent writers

Two requests that load the same aggregate at version 5 and both append
version 6 race for the same row of the unique key. The database settles
it: one commits, and the other's `INSERT` is refused and thrown as
`Kinetis\EventSourcing\AggregateVersionConflict`, whose previous
exception is the unique violation. Nothing reads ahead to check the
version, and nothing retries: retrieve the aggregate again and decide on
its current state, or report the conflict to the caller.

```{warning}
Let `AggregateVersionConflict` propagate out of the transaction callback.
Caught inside it, the transaction goes on to commit. PostgreSQL has
aborted the transaction at the refused statement, so its commit rolls
everything back and throws `Kinetis\Persistence\Exception\TransactionAbortedException`
with the unique violation as its previous exception. MySQL and MariaDB
refuse only the statement: the commit succeeds and keeps every other
write of the transaction, entity rows and enlisted jobs included, without
the conflicting events.
```

| Failure | Thrown as | Outcome |
| --- | --- | --- |
| Another writer holds the version | `AggregateVersionConflict` | Nothing of this append was written. Retrieve again. |
| Any other statement failure, including a MySQL deadlock or lock-wait timeout | EventSauce `UnableToPersistMessages`, previous the `QueryException` | The transaction failed. {doc}`persistence`'s "When a write's outcome is unknown" applies. |
| A listener refusing the event | The listener's exception, such as `UnserializableJobException` | The append rolls back with the transaction. |
| A `COMMIT` that fails | The driver's exception, unchanged | Unknown. Establish what the stream holds before appending again. |

## Listeners

Each stored event is dispatched through
`Kinetis\DatabaseBridge\TransactionalEventDispatcher`, in the order the
aggregate recorded them, on the transaction that appended them
({doc}`events`' "Dispatching inside a transaction"). Listeners receive
the event object itself, routed by its exact class, so an ordinary
`#[Listener]` method typed on `OrderShipped` handles it, and
`ShouldQueue` defers it to a worker:

- **Enlisted.** With {doc}`queue-sql` installed and its queue on the same
  database, a queued listener's job is written on the transaction: it
  exists exactly when the events commit.
- **Pushed after the commit.** Without `kinetis/queue-sql`, or with the
  queue on another database, enlistment is declined and the job is pushed
  once the `COMMIT` returns. A process that stops between the `COMMIT` and
  the push loses that job.
- **In process.** A listener that is not queued runs after the commit. A
  failure is logged and the events stay committed.

A queued listener's event holds only values the queue's wire format
admits: scalars, arrays, backed enums and `DateTimeImmutable` as
constructor arguments ({doc}`queue`). An enlisted listener refuses any
other event with `UnserializableJobException` from `persist()`, which
rolls the append back. An event holding value objects can still go to
in-process listeners. A `StoppableEventInterface` event is refused. A
listener sees no stream metadata: no version and no recording time.

Delivery is at least once: a worker can run a job again after it already
did the work ({doc}`queue`'s
["A job can run more than once"](queue.md#a-job-can-run-more-than-once)).

### Projections

A projection whose result depends on the order of events reads the
aggregate's current state rather than the event it was handed. Jobs for
one stream can run in any order and more than once, and the current state
is the same each time:

```{code-block} php
use Kinetis\Events\Listener;
use Kinetis\Events\ShouldQueue;

final readonly class ProjectOrderSummary implements ShouldQueue
{
    public function __construct(
        private AggregateRepositories $repositories,
        private OrderSummaries $summaries,
    ) {}

    #[Listener]
    public function placed(OrderPlaced $event): void
    {
        $this->project($event->orderId);
    }

    #[Listener]
    public function shipped(OrderShipped $event): void
    {
        $this->project($event->orderId);
    }

    private function project(string $orderId): void
    {
        $order = $this->repositories->for(Order::class)->retrieve(OrderId::fromString($orderId));
        $this->summaries->upsert($order->summary());
    }
}
```

The worker resolves `AggregateRepositories` in the job's own request
scope. `OrderSummaries` is an application read model whose `upsert()`
writes one row per order, from what the aggregate's own `summary()`
method returns. A projection may use the event alone when the
event carries everything the row needs and writing it twice changes
nothing, as {doc}`domain-models`' "The read side" does.

## Serialization and event names

The package binds EventSauce's `ConstructingMessageSerializer` once per
worker. An event implementing EventSauce's `SerializablePayload` is
written through its own `toPayload()` and rebuilt with `fromPayload()`;
any other event is mapped from its constructor properties. Payloads are
rebuilt through constructors, never `unserialize()`.

Class names are stored as dotted snake-case names: `App\Domain\OrderShipped`
becomes `app.domain.order_shipped`, in the event type header, and the
aggregate class in `aggregate_type`. Two consequences:

- Renaming or moving an event, id or aggregate class changes its stored
  name, and stored rows no longer resolve. Map the old name explicitly or
  upcast it, as below.
- The mapping does not round-trip an underscore in a class name:
  `Order_Line` is stored as `order_line` and read back as `OrderLine`.

To pin names, rebind `ClassNameInflector` in `bootstrap.php`
({doc}`bootstrapping`). The serializer and header decorator resolve it,
so one binding covers events, aggregate ids and aggregate types, and the
map lists all three:

```{code-block} php
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;

$app->bind(ClassNameInflector::class, static fn (): ClassNameInflector => new ExplicitlyMappedClassNameInflector([
    Order::class => 'order',
    OrderId::class => 'order_id',
    OrderPlaced::class => 'order_placed',
    OrderShipped::class => ['order_shipped', 'app.domain.order_shipped'],
]));
```

A class given a list writes its first name and reads every name in the
list, so a renamed class keeps reading the rows stored under its earlier
name.

To change an event's shape, rebind `MessageSerializer` to EventSauce's
`UpcastingMessageSerializer`, which rewrites each stored message before
it is rebuilt. Construct the payload serializer explicitly: left
unspecified, `ConstructingMessageSerializer` resolves a process-wide
default chosen from an environment variable.

```{code-block} php
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializerSupportingObjectMapperAndSerializablePayload;
use EventSauce\EventSourcing\Upcasting\UpcasterChain;
use EventSauce\EventSourcing\Upcasting\UpcastingMessageSerializer;
use Kinetis\Container\AppScope;

$app->bind(MessageSerializer::class, static fn (AppScope $app): MessageSerializer => new UpcastingMessageSerializer(
    new ConstructingMessageSerializer(
        $app->get(ClassNameInflector::class),
        new PayloadSerializerSupportingObjectMapperAndSerializablePayload(),
    ),
    new UpcasterChain(new ClientRenamedToCustomer()),
));
```

`ClientRenamedToCustomer` is an application `Upcaster` whose
`upcast(array $message): array` renames the payload key for the event
types it recognises and returns every other message unchanged.

## Reading the whole store

To rebuild a read model from scratch, page through every stored message
with a `SqlMessageRepository` and an EventSauce `OffsetCursor`. The
cursor's offset is the last `id` read:

```{code-block} php
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\OffsetCursor;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Kinetis\EventSourcing\SqlMessageRepository;

$messages = new SqlMessageRepository($this->db, $this->serializer, $this->inflector->classNameToType(Order::class));
$cursor = OffsetCursor::fromStart(limit: 500);

do {
    $page = $messages->paginate($cursor);
    $read = 0;

    foreach ($page as $message) {
        $this->rebuild->apply($message->aggregateRootId(), $message->payload());
        ++$read;
    }

    $cursor = $page->getReturn();
} while ($read > 0);
```

`paginate()` walks every aggregate type in `id` order, rebuilding each
message's aggregate id from its headers. It is for rebuilds, not for
following new events: an `id` is assigned when the row is inserted, not
when its transaction commits, so a concurrent writer can commit a lower
`id` after a reader has passed it. Follow new events through listeners.

## Snapshots

EventSauce's `ConstructingAggregateRootRepositoryWithSnapshotting` works
over these repositories with an application `SnapshotRepository`. Build
it on the same link as the repository it wraps:

```{code-block} php
use EventSauce\EventSourcing\Snapshotting\ConstructingAggregateRootRepositoryWithSnapshotting;

$orders = new ConstructingAggregateRootRepositoryWithSnapshotting(
    Order::class,
    new SqlMessageRepository($this->db, $this->serializer, $this->inflector->classNameToType(Order::class)),
    $this->snapshots,
    $this->repositories->for(Order::class),
);
```

The package ships no snapshot storage.

## Personal data

Payloads are stored as written and the table is append-only. An event
holding personal data keeps it for the life of the stream; erasing it,
for instance by encrypting per subject and discarding the key, is the
application's design and outside this package.

## Not provided

No projection runner, subscriptions or catch-up polling, no replay
command, no snapshot store, no command bus, no event ids, no locking
reads and no automatic retry. The package has no configuration keys.

## See also

- {doc}`events`: listeners and `TransactionalEventDispatcher`.
- {doc}`queue-sql`: enlisting queued listeners in the transaction.
- {doc}`domain-models`: aggregates stored as rows.
- {doc}`persistence`: transactions and unknown outcomes.
- The [package README](https://github.com/kinetis-dev/event-sourcing):
  the classes and the bindings.
