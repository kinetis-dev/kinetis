<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/database-bridge</strong>
  <br>
  <strong>Kinetis wiring for kinetis/persistence</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/database-bridge"><img src="https://img.shields.io/packagist/v/kinetis/database-bridge?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/database-bridge"><img src="https://img.shields.io/packagist/dt/kinetis/database-bridge" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/database-bridge"><img src="https://img.shields.io/packagist/php-v/kinetis/database-bridge" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/database-bridge"><img src="https://img.shields.io/packagist/l/kinetis/database-bridge" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

[`kinetis/persistence`](https://github.com/kinetis-dev/persistence)
depends on no Kinetis package. This package connects it to a Kinetis
application: the `DB_*` configuration keys, a binding for every
configured connection, SQL spans through Kinetis telemetry, a lazy request-scoped
`TransactionGuard`, and, with [`kinetis/orm`](https://github.com/kinetis-dev/orm)
installed, compiled entity metadata, one ORM factory per connection an
entity names and request-scoped entity managers.

```sh
composer require kinetis/database-bridge
```

With `DB_CONNECTION` set, application code constructor-injects the
connection and a `TransactionGuard` with no bootstrap code of its own.
Type the connection as its dialect contract (`MysqlLink` or
`PostgresLink`) or as the dialect-neutral `SqlLink`; both resolve to the
same link:

```php
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\TransactionGuard;

final readonly class OrderController
{
    public function __construct(
        private MysqlLink $db,
        private TransactionGuard $transactions,
    ) {}

    #[Post('/orders')]
    public function store(): array
    {
        return $this->transactions->transaction($this->db, static function (SqlTransaction $tx): array {
            $tx->execute('UPDATE inventory SET stock = stock - 1 WHERE sku = ?', ['SKU-1']);

            return ['status' => 'created'];
        });
    }
}
```

## Provides

Installing this package is what opts it in. It registers the
following automatically, through the `extra.kinetis` declaration in its
`composer.json` (see
[kinetis.dev/docs/cli.html](https://kinetis.dev/docs/cli.html)):

- **Connection bindings**: every connection whose `DB_CONNECTION` or
  `DB_<NAME>_CONNECTION` is set is bound as `db.default` or `db.<name>`,
  built from that connection's keys and closed when the application scope
  is disposed. `db.default` and every connection an entity names open
  while the application boots, after your `bootstrap.php`; any other
  opens on its first `get()`. Binding the same id in your
  `bootstrap.php` replaces the connection before anything is built: this
  package then opens no client for it, and yours stays yours to close.
  `DB_APP_CONNECTION` is refused, since its keys would collide with
  `DB_APP_NAME`.
- **Readiness checks**: every connection that opens while the
  application boots is checked by `GET /__kinetis/ready` with `SELECT 1`,
  reported under its binding id; a connection that opens on first use is
  not. See
  [Liveness and readiness](https://kinetis.dev/docs/runtime-adapters.html#liveness-and-readiness).
- **Read replicas**: a connection whose `DB_READ_HOSTS` (or
  `DB_<NAME>_READ_HOSTS`) lists replica hosts opens one pool per replica
  with its primary, every other key shared. On a safe HTTP request
  (`GET`, `HEAD`, `OPTIONS`, `QUERY`), `db.<name>`, the contract types
  and the request's entity managers and ORM factories resolve a
  read-replica link: the query builder's selects run on one replica the
  request picks, until the request writes, begins a transaction (an
  `OrmFactory::transaction()` included) or loses its replica, and
  every other statement runs on the primary. Every other scope resolves
  the primary link itself. `DB_READ_FALLBACK` decides what a down
  replica costs: `primary` (the default) moves reads to the primary,
  `fail` fails them and adds a readiness check per replica. The rules,
  the cooldown and the trade-offs are in
  [Read replicas](https://kinetis.dev/docs/persistence.html#read-replicas).
- **Contract types**: with `DB_CONNECTION` set, its dialect's contract
  (`Kinetis\Persistence\Contract\MysqlLink` or `Contract\PostgresLink`)
  and `Kinetis\Persistence\Contract\SqlLink` resolve `db.default` on
  every lookup, your replacement included; a `db.default` of the other
  dialect is refused naming both. `DB_CONNECTION` must still name the
  dialect when you bind `db.default` yourself. Binding a contract type
  replaces only that alias. Without `DB_CONNECTION`, no contract type is
  bound.
- **Lazy transaction cleanup**: every request scope (an HTTP request, a
  queued job, an MCP message, a command) receives a lazy
  `Kinetis\Persistence\TransactionGuard` binding. Resolving it builds the
  guard and registers `rollbackDangling()` on that scope's disposal; a
  scope that never resolves it builds no guard and registers no cleanup.
- **Transactional events**: `Kinetis\DatabaseBridge\TransactionalEventDispatcher`
  is autowired per request scope, like `Kinetis\Events\EventDispatcher`.
  `dispatch($transaction, $event)` hands each `ShouldQueue` listener to
  the bound `TransactionalListenerInvoker`, which writes its job on the
  transaction, and runs every other listener, queued ones through
  `ListenerInvokerInterface`, once the transaction committed. Nothing runs
  on a rollback, and a listener failure after the commit is reported and
  logged without stopping the rest. `kinetis/queue-sql` binds the invoker;
  without it, every queued listener is pushed after the commit. See
  [kinetis.dev/docs/events.html](https://kinetis.dev/docs/events.html#dispatching-inside-a-transaction).
- **Telemetry**: every client this package builds reports its queries
  and transactions through Kinetis telemetry, so installing
  [`kinetis/telemetry`](https://github.com/kinetis-dev/telemetry) turns
  them into spans.
- **ORM wiring**, once [`kinetis/orm`](https://github.com/kinetis-dev/orm)
  is installed alongside it (this package does not install it): classes
  marked `#[Entity]` under the project's PSR-4 roots are compiled into the
  AOT cache with the rest of discovery. `Kinetis\Orm\OrmFactoryRegistry`
  is bound for the worker over the `db.<name>` link of every connection
  an entity names, and of the default connection when `db.default` is
  bound, and every request scope receives a lazy
  `Kinetis\Orm\EntityManagerRegistry`, created on first resolution and
  closed with that scope. `Kinetis\Orm\OrmFactory` and the request's
  `Kinetis\Orm\EntityManager` are the default connection's entries of
  the two. A connection an entity names with no `db.<name>` binding makes
  the registry throw
  `Kinetis\DatabaseBridge\Exception\DatabaseNotConfiguredException`
  naming `DB_CONNECTION` or `DB_<NAME>_CONNECTION`. Each manager and
  each factory the request scope resolves runs on its connection's
  `db.<name>` as that scope resolves it, so code outside the ORM that
  resolves `db.<name>` from the same scope gets the link the entities
  use. See
  [kinetis.dev/docs/orm.html](https://kinetis.dev/docs/orm.html).

[`kinetis/migrations`](https://github.com/kinetis-dev/migrations)
requires this package and registers its own `migrate*` commands, which
connect through `ConnectionFactory::singleSession()`.
[`kinetis/query-builder`](https://github.com/kinetis-dev/query-builder)
needs no binding: construct `new Query($link)` per statement over the
link this package binds. How each capability composes with the bridge:
[kinetis.dev/docs/persistence.html](https://kinetis.dev/docs/persistence.html).

## Configuration

Read from the environment (or `.env`) via `Kinetis\Config`. Every key is
scoped.

| Key | Default | Purpose |
|---|---|---|
| `DB_CONNECTION` | *(unset: no connection built)* | `mysql` or `pgsql`. |
| `DB_HOST` | `127.0.0.1` | Server host. |
| `DB_PORT` | `3306` / `5432` | Per dialect; a valid TCP port. |
| `DB_NAME` | `app` | Database name. |
| `DB_USER` | `app` | User. |
| `DB_PASSWORD` | *(required)* | Password. |
| `DB_DRIVER` | `auto` | `auto` (native under the Kinetis HTTP server, the AMPHP runtime, FrankenPHP worker mode or RoadRunner, PDO otherwise), `native`, or `pdo`. |
| `DB_CHARSET` | `utf8mb4` (MySQL) | Connection charset. |
| `DB_COLLATION` | none | MySQL collation (`SET NAMES ... COLLATE`). |
| `DB_SSLMODE` | none | `disable`/`require`/`verify-ca`/`verify-full` on every driver; libpq additionally accepts `allow`/`prefer`. |
| `DB_SSL_CA` | none | CA bundle path for the verify modes. |
| `DB_SSL_CERT` | none | Client certificate for mutual TLS; requires `DB_SSL_KEY`. |
| `DB_SSL_KEY` | none | Client private key; requires `DB_SSL_CERT`. Postgres requires `0600` permissions. |
| `DB_CONNECT_TIMEOUT` | none | Seconds. |
| `DB_APP_NAME` | none | Postgres `application_name`. |
| `DB_COMPRESSION` | none | MySQL protocol compression. |
| `DB_MAX_CONNECTIONS` | `8` | Async drivers' pool width: per server process under the Kinetis HTTP server and the AMPHP runtime (`APP_CORES` processes), per worker thread under FrankenPHP, per worker process under RoadRunner. |
| `DB_WARM_CONNECTIONS` | `0`; `DB_MAX_CONNECTIONS` under the Kinetis HTTP server and the AMPHP runtime | Connections opened when the link is built instead of on first use; load-bearing for the mysqli driver under worker mode. |
| `DB_READ_HOSTS` | none | Comma-separated read-replica hosts; each replica takes every other key from its connection. A blank entry, a repeated host or the primary's `DB_HOST` fails the boot. |
| `DB_READ_FALLBACK` | `primary` | What a down replica costs a read: `primary` runs it on the primary, `fail` fails it. |

Scoped keys follow the named-connection convention: the connection
name inserts after the first segment: `DB_HOST` + `reporting` →
`DB_REPORTING_HOST`. Full reference across every package:
[kinetis.dev/docs/config.html](https://kinetis.dev/docs/config.html).

## Installation

```sh
composer require kinetis/database-bridge
```

Requires PHP 8.5 or 8.6, [`kinetis/framework`](https://github.com/kinetis-dev/framework),
and [`kinetis/persistence`](https://github.com/kinetis-dev/persistence),
plus the extension for the driver you use: `ext-mysqli`, `ext-pgsql`
(with `ext-sockets`), `ext-pdo_mysql` or `ext-pdo_pgsql`. Full
documentation:
[kinetis.dev/docs/persistence.html](https://kinetis.dev/docs/persistence.html).

## License

MIT. See [LICENSE](LICENSE).
