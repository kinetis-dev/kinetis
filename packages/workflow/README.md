<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/workflow</strong>
  <br>
  <strong>Durable, step-checkpointed workflows replayed by queue workers over MySQL/Postgres</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/workflow"><img src="https://img.shields.io/packagist/v/kinetis/workflow?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/workflow"><img src="https://img.shields.io/packagist/dt/kinetis/workflow" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/workflow"><img src="https://img.shields.io/packagist/php-v/kinetis/workflow" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/workflow"><img src="https://img.shields.io/packagist/l/kinetis/workflow" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Writes a multi-step business process as one method that survives
crashes, deploys and long waits. Each step's result is recorded in MySQL
or Postgres; a [`kinetis/queue`](https://github.com/kinetis-dev/queue)
worker replays the method from the top, gets every recorded result back
without running its step again, and continues from the first step that
has not completed.

```php
use DateInterval;
use Kinetis\Workflow\Attributes\Workflow;
use Kinetis\Workflow\Exception\StepFailed;
use Kinetis\Workflow\WorkflowContext;

#[Workflow('order.fulfil')]
final readonly class FulfilOrder
{
    public function __construct(private Payments $payments, private Shipping $shipping) {}

    public function run(WorkflowContext $wf, string $orderId): string
    {
        $charge = $wf->step('charge', fn () => $this->payments->charge($orderId, key: $wf->stepKey()));

        try {
            $label = $wf->step('ship', fn () => $this->shipping->createLabel($orderId), maxAttempts: 5);
        } catch (StepFailed $e) {
            $wf->step('refund', fn () => $this->payments->refund($charge));
            throw $e;
        }

        $confirmed = $wf->awaitSignal('delivered', timeout: new DateInterval('P14D'));
        if ($confirmed === null) {
            $wf->step('escalate', fn () => $this->shipping->escalate($orderId));
        }

        return $label;
    }
}
```

```php
$id = $workflows->start(FulfilOrder::class, ['orderId' => '42'], id: 'order:42');
$workflows->signal($id, 'delivered', ['at' => '2026-12-24T10:00:00Z']);
$workflows->cancel($id);
$workflows->status($id);
```

```sh
vendor/bin/kinetis workflow:recover                  # wake due runs; schedule it every minute
vendor/bin/kinetis workflow:prune --older-than=30d   # delete old settled runs
```

## The runs need tables

Copy the stub matching the database connection into your
[`kinetis/migrations`](https://github.com/kinetis-dev/migrations)
`migrations/` directory with a timestamp prefix, and run
`vendor/bin/kinetis migrate`:

```text
vendor/kinetis/workflow/resources/migrations/create_kinetis_workflow_tables.mysql.php.stub
vendor/kinetis/workflow/resources/migrations/create_kinetis_workflow_tables.pgsql.php.stub
```

## Delivery

A `transaction()` step's writes on the workflow tables' database commit
exactly once, with its record. A `step()` runs at least once; pass
`stepKey()` to an idempotent external call. Keep recorded calls in their
order across deploys and add new ones after them. See
[kinetis.dev/docs/workflows.html](https://kinetis.dev/docs/workflows.html#delivery).

## Installation

```sh
composer require kinetis/workflow
```

Requires PHP 8.5 or 8.6, [`kinetis/framework`](https://github.com/kinetis-dev/framework),
[`kinetis/persistence`](https://github.com/kinetis-dev/persistence),
[`kinetis/database-bridge`](https://github.com/kinetis-dev/database-bridge),
which binds the connection holding the tables, and
[`kinetis/queue`](https://github.com/kinetis-dev/queue). With
[`kinetis/queue-sql`](https://github.com/kinetis-dev/queue-sql) on the
same database, continuation jobs commit with the writes that need them.
Full documentation:
[kinetis.dev/docs/workflows.html](https://kinetis.dev/docs/workflows.html).

## License

MIT. See [LICENSE](LICENSE).
