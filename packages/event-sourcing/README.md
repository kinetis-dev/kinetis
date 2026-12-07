<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/event-sourcing</strong>
  <br>
  <strong>Event-sourced aggregates on the Kinetis SQL layer, with events dispatched in the appending transaction</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/event-sourcing"><img src="https://img.shields.io/packagist/v/kinetis/event-sourcing?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/event-sourcing"><img src="https://img.shields.io/packagist/dt/kinetis/event-sourcing" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/event-sourcing"><img src="https://img.shields.io/packagist/php-v/kinetis/event-sourcing" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/event-sourcing"><img src="https://img.shields.io/packagist/l/kinetis/event-sourcing" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Stores aggregates built with the EventSauce library as their events, in
one MySQL, MariaDB or PostgreSQL table, through the non-blocking clients
of `kinetis/persistence`. Every stored event is dispatched to Kinetis
listeners in the transaction that appends it, so a queued listener's job
on `kinetis/queue-sql` commits or rolls back with the events.

The [event sourcing guide](https://kinetis.dev/docs/event-sourcing.html)
is the full contract: transactions, concurrent writers, listeners,
projections, serialization and rebuilds.

## Usage

```php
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

Inside a transaction the caller owns, a raw `SqlTransaction` or an ORM
session's `SessionTransaction`, bind the repository to it:

```php
$orders = $this->repositories->for(Order::class, on: $tx);
$order = $orders->retrieve($id);   // reads on $tx
$order->ship();
$orders->persist($order);          // appends and dispatches on $tx; never commits
```

A writer that loses the race for a stream version gets
`Kinetis\EventSourcing\AggregateVersionConflict`. Let it propagate out of
the transaction callback, so nothing of that transaction commits.

## The store needs a table

Two ready-to-copy migration stubs, one per dialect:

```
vendor/kinetis/event-sourcing/resources/migrations/create_kinetis_events_table.mysql.php.stub
vendor/kinetis/event-sourcing/resources/migrations/create_kinetis_events_table.pgsql.php.stub
```

Copy the one matching your database into your own `migrations/`
directory with a timestamp prefix, then run `vendor/bin/kinetis migrate`.

## Classes

| Class | Lifetime | Role |
| --- | --- | --- |
| `AggregateRepositories` | Request scope | `for(class, on: ?SqlTransaction)`: the repository of one aggregate class on the pool or on a caller's transaction. |
| `EventSourcedRepository` | Per call | EventSauce `AggregateRootRepository`: `retrieve()`, `persist()`, `persistEvents()`. |
| `SqlMessageRepository` | Per use | EventSauce `MessageRepository` over `kinetis_events` for one aggregate type, with chunked stream reads and `paginate()` for rebuilds. |
| `AggregateVersionConflict` | | An append lost the race for a stream version. |
| `PackageBootstrap` | | Binds `ClassNameInflector`, `MessageSerializer` and `MessageDecorator` once per worker, and `AggregateRepositories` per request scope. |

Rebind `ClassNameInflector` or `MessageSerializer` in the application's
`bootstrap.php` to pin stored class names or to upcast earlier event
shapes; the guide shows both.

## Installation

```sh
composer require kinetis/event-sourcing
```

Requires `kinetis/database-bridge` with a configured `DB_*` connection.
Install `kinetis/queue-sql` on the same database to enlist queued
listeners' jobs in the appending transaction.

## License

MIT. See [LICENSE](LICENSE).
