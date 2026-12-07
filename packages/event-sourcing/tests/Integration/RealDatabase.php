<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Integration;

use Kinetis\Migrations\Migration;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;

/**
 * Connections to the real servers the integration suite is gated on, with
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
        }

        return $link;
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
