<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Integration;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\DatabaseBridge\PackageBootstrap as DatabaseBridgeBootstrap;
use Kinetis\EventSourcing\AggregateRepositories;
use Kinetis\EventSourcing\PackageBootstrap;
use Kinetis\EventSourcing\Tests\Fixtures\QueuedOrderListener;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingOrderListener;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Events\ListenerInvokerInterface;
use Kinetis\Migrations\Migration;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;
use Kinetis\Queue\QueuedListenerInvoker;
use Kinetis\Queue\QueueInterface;
use Kinetis\QueueSql\PackageBootstrap as QueueSqlBootstrap;
use Kinetis\QueueSql\SqlQueue;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A request scope wired as an application with kinetis/database-bridge,
 * kinetis/queue-sql on the same database and this package would have it,
 * and connections to the real servers the integration suite is gated on, with
 * kinetis_events and kinetis_queue_jobs created from the shipped migration
 * stubs. MYSQL_HOST points at MySQL or MariaDB; POSTGRES_HOST at
 * PostgreSQL. A test whose server is not configured is skipped.
 */
trait RealDatabase
{
    /** @var list<SqlLink> */
    private array $links = [];

    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            $link->close();
        }

        $this->links = [];
    }

    /** @return iterable<string, array{'mysql'|'pgsql'}> */
    public static function dialects(): iterable
    {
        yield 'MySQL' => ['mysql'];
        yield 'PostgreSQL' => ['pgsql'];
    }

    /** @param 'mysql'|'pgsql' $dialect */
    private function connect(string $dialect, bool $reset = true): MysqliAsyncClient|PgsqlAsyncClient
    {
        $host = self::host($dialect);
        $link = $dialect === 'mysql'
            ? new MysqliAsyncClient($host, getenv('MYSQL_USER') ?: 'testuser', getenv('MYSQL_PASSWORD') ?: 'testpass', getenv('MYSQL_DATABASE') ?: 'testdb', (int) (getenv('MYSQL_PORT') ?: 3306))
            : new PgsqlAsyncClient($host, getenv('POSTGRES_USER') ?: 'testuser', getenv('POSTGRES_PASSWORD') ?: 'testpass', getenv('POSTGRES_DATABASE') ?: 'testdb', (int) (getenv('POSTGRES_PORT') ?: 5432));
        $this->links[] = $link;

        if ($reset) {
            $link->query('DROP TABLE IF EXISTS kinetis_events');
            $link->query('DROP TABLE IF EXISTS kinetis_queue_jobs');
            self::migration(__DIR__ . "/../../resources/migrations/create_kinetis_events_table.{$dialect}.php.stub")->up($link);
            self::migration(__DIR__ . "/../../vendor/kinetis/queue-sql/resources/migrations/create_kinetis_queue_jobs_table.{$dialect}.php.stub")->up($link);
            $link->query('DROP TABLE IF EXISTS acme_shipments');
            $link->query('CREATE TABLE acme_shipments (order_id VARCHAR(64) NOT NULL PRIMARY KEY, carrier VARCHAR(64) NOT NULL)');
        }

        return $link;
    }

    /**
     * A fresh request scope's repositories, with $listener receiving the
     * in-process listener calls. $configure runs ahead of boot, after the
     * package bootstraps, as an application's bootstrap.php does.
     *
     * @param (callable(AppScope): void)|null $configure
     */
    private static function repositories(SqlLink $link, RecordingOrderListener $listener, ?callable $configure = null): AggregateRepositories
    {
        $registry = new EventListenerRegistry();
        $registry->register(QueuedOrderListener::class);
        $registry->register(RecordingOrderListener::class);
        $queue = new SqlQueue($link);

        $app = new AppScope();
        new DatabaseBridgeBootstrap()->register($app, new Config([]));
        new QueueSqlBootstrap()->register($app, new Config([]));
        new PackageBootstrap()->register($app, new Config([]));
        $app->instance(SqlLink::class, $link);
        $app->instance(LoggerInterface::class, new NullLogger());
        $app->instance(EventListenerRegistry::class, $registry);
        $app->instance(QueueInterface::class, $queue);
        $app->instance(ListenerInvokerInterface::class, new QueuedListenerInvoker($queue));

        if ($configure !== null) {
            $configure($app);
        }

        $app->boot();
        $scope = $app->createRequestScope();
        $scope->instance(RecordingOrderListener::class, $listener);

        return $scope->get(AggregateRepositories::class);
    }

    /** @param 'mysql'|'pgsql' $dialect */
    private static function host(string $dialect): string
    {
        $variable = $dialect === 'mysql' ? 'MYSQL_HOST' : 'POSTGRES_HOST';
        $host = getenv($variable);

        if ($host === false) {
            self::markTestSkipped("{$variable} is not set; real-backend tests are environment-gated.");
        }

        return $host;
    }

    private static function migration(string $path): Migration
    {
        /** @var Migration */
        return require $path;
    }

    private static function rowCount(SqlLink $link, string $table): int
    {
        return (int) ($link->query("SELECT COUNT(*) AS c FROM {$table}")->fetchRow()['c'] ?? -1);
    }
}
