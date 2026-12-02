<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/scheduler</strong>
  <br>
  <strong>Recurring jobs and commands declared with #[Schedule], each slot claimed once and run by the queue worker</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/scheduler"><img src="https://img.shields.io/packagist/v/kinetis/scheduler?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/scheduler"><img src="https://img.shields.io/packagist/dt/kinetis/scheduler" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/scheduler"><img src="https://img.shields.io/packagist/php-v/kinetis/scheduler" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/scheduler"><img src="https://img.shields.io/packagist/l/kinetis/scheduler" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.

Runs jobs and commands on a recurring schedule declared in code. The
scheduler claims each due slot once in a MySQL or Postgres table and
pushes a job for it onto [`kinetis/queue`](https://github.com/kinetis-dev/queue),
where the existing `queue:work` worker runs it. Any number of scheduler
replicas can run side by side.

```php
use Kinetis\Scheduler\Attributes\Schedule;

#[Schedule(cron: '0 3 * * *', command: 'session:gc')]
#[Schedule(everySeconds: 30, command: 'app:sync-prices')]
final class Schedules
{
}
```

```sh
vendor/bin/kinetis schedule:work                 # claim and enqueue due slots every second
vendor/bin/kinetis schedule:run                  # one pass, for an external timer every minute
vendor/bin/kinetis schedule:list                 # every entry and its next due time
```

On a class implementing `Kinetis\Queue\Job`, `#[Schedule]` schedules that
job, with `arguments` as its named constructor arguments.

## The claims need a table

Copy the stub matching the default database connection into your
[`kinetis/migrations`](https://github.com/kinetis-dev/migrations)
`migrations/` directory with a timestamp prefix, and run
`vendor/bin/kinetis migrate`:

```text
vendor/kinetis/scheduler/resources/migrations/create_kinetis_schedule_claims_table.mysql.php.stub
vendor/kinetis/scheduler/resources/migrations/create_kinetis_schedule_claims_table.pgsql.php.stub
```

## Delivery

A due slot is enqueued at least once, and exactly once with
[`kinetis/queue-sql`](https://github.com/kinetis-dev/queue-sql); the job
then runs at least once. A slot not claimed within 60 seconds is dropped
and never caught up. See
[kinetis.dev/docs/scheduler.html](https://kinetis.dev/docs/scheduler.html#delivery).

## Installation

```sh
composer require kinetis/scheduler
```

Requires PHP 8.4 or 8.5, [`kinetis/framework`](https://github.com/kinetis-dev/framework),
[`kinetis/queue`](https://github.com/kinetis-dev/queue),
[`kinetis/persistence`](https://github.com/kinetis-dev/persistence),
[`kinetis/database-bridge`](https://github.com/kinetis-dev/database-bridge) and
[`dragonmantank/cron-expression`](https://github.com/dragonmantank/cron-expression).
Full documentation:
[kinetis.dev/docs/scheduler.html](https://kinetis.dev/docs/scheduler.html).

## License

MIT — see [LICENSE](LICENSE).
