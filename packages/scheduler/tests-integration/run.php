<?php

declare(strict_types=1);

/**
 * Two schedulers racing for the same slots with kinetis/queue-sql: every
 * slot ends with one claim and one queued row, because the job row is
 * written on the claim's own transaction. Runs against the MySQL server
 * at MYSQL_HOST and the Postgres server at POSTGRES_HOST, whichever are
 * set. Run by its own CI job rather than the PHPUnit suite, because
 * `kinetis_queue_jobs` on the shared coverage servers belongs to other
 * suites.
 */

require __DIR__ . '/../vendor/autoload.php';

use Kinetis\Console\CommandRegistry;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\QueueSql\SqlQueue;
use Kinetis\Scheduler\Attributes\Schedule;
use Kinetis\Scheduler\ScheduleEntry;
use Kinetis\Scheduler\Scheduler;
use Kinetis\Scheduler\ScheduleRegistry;
use Kinetis\Scheduler\Tests\Fixtures\Project\NightlyReport;
use Kinetis\Scheduler\Tests\Integration\Backend;
use Psr\Log\NullLogger;

use function Kinetis\Async\concurrently;

function check(string $label, bool $condition): void
{
    echo ($condition ? 'OK   ' : 'FAIL ') . $label . "\n";

    if (!$condition) {
        exit(1);
    }
}

function rows(MysqlLink|PostgresLink $link, string $table): int
{
    return (int) ($link->execute("SELECT COUNT(*) AS n FROM {$table}")->fetchRow()['n'] ?? -1);
}

$dialects = array_keys(array_filter([
    'mysql' => getenv('MYSQL_HOST') !== false,
    'pgsql' => getenv('POSTGRES_HOST') !== false,
]));

if ($dialects === []) {
    fwrite(STDERR, "Neither MYSQL_HOST nor POSTGRES_HOST is set.\n");
    exit(1);
}

$entry = ScheduleEntry::declare(
    NightlyReport::class,
    new Schedule(everySeconds: 10, queue: 'reports'),
    static fn (): CommandRegistry => new CommandRegistry(),
);
$registry = ScheduleRegistry::fromArray(['entries' => [$entry->toArray()]]);

foreach ($dialects as $dialect) {
    $setup = Backend::link($dialect);
    Backend::migrate($setup, Backend::claimStubs(), 'kinetis_schedule_claims');
    Backend::migrate($setup, __DIR__ . '/../vendor/kinetis/queue-sql/resources/migrations', 'kinetis_queue_jobs');

    $first = Backend::link($dialect);
    $second = Backend::link($dialect);

    concurrently([
        static fn (): bool => new Scheduler($registry, $first, new SqlQueue($first), new NullLogger())->runOnce(1_800_000_000),
        static fn (): bool => new Scheduler($registry, $second, new SqlQueue($second), new NullLogger())->runOnce(1_800_000_000),
    ]);

    check("{$dialect}: six slots claimed once each", rows($setup, 'kinetis_schedule_claims') === 6);
    check("{$dialect}: six jobs queued once each", rows($setup, 'kinetis_queue_jobs') === 6);

    $job = new SqlQueue($setup)->pop(1, ['reports']);
    check("{$dialect}: the queued job is the scheduled one", $job?->class === NightlyReport::class);

    $setup->execute('DROP TABLE kinetis_queue_jobs');

    foreach ([$setup, $first, $second] as $link) {
        $link->close();
    }
}
