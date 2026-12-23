<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Integration;

use Kinetis\Migrations\Migration;
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\SqlConnectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The environment gate for the real-database tests: MYSQL_HOST for the
 * MySQL family, POSTGRES_HOST for Postgres. A test whose server is not
 * configured is skipped, so the default suite needs no database.
 */
final class Backend
{
    private function __construct() {}

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        yield 'MySQL family' => ['mysql'];
        yield 'Postgres' => ['pgsql'];
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    public static function definition(string $dialect): ConnectionDefinition
    {
        $prefix = $dialect === 'mysql' ? 'MYSQL' : 'POSTGRES';
        $host = getenv("{$prefix}_HOST");

        if ($host === false) {
            TestCase::markTestSkipped("{$prefix}_HOST is not set; real-backend tests are environment-gated.");
        }

        return new ConnectionDefinition(
            $dialect,
            $host,
            getenv("{$prefix}_DATABASE") ?: 'testdb',
            getenv("{$prefix}_USER") ?: 'testuser',
            getenv("{$prefix}_PASSWORD") ?: 'testpass',
            (int) (getenv("{$prefix}_PORT") ?: ($dialect === 'mysql' ? 3306 : 5432)),
            'native',
            new ConnectionOptions(maxConnections: 8),
        );
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    public static function link(string $dialect): MysqlLink|PostgresLink
    {
        return SqlConnectionFactory::create(self::definition($dialect));
    }

    /**
     * Recreates the workflow tables from the shipped stub, the queue's
     * table from kinetis/queue-sql's, and the effects table the fixtures
     * write.
     */
    public static function migrate(MysqlLink|PostgresLink $link): void
    {
        $dialect = $link instanceof MysqlLink ? 'mysql' : 'pgsql';

        foreach (['kinetis_workflow_signals', 'kinetis_workflow_steps', 'kinetis_workflow_runs', 'kinetis_queue_jobs', 'workflow_test_effects'] as $table) {
            $link->execute("DROP TABLE IF EXISTS {$table}");
        }

        foreach ([
            \dirname(__DIR__, 2) . "/resources/migrations/create_kinetis_workflow_tables.{$dialect}.php.stub",
            \dirname(__DIR__, 2) . "/vendor/kinetis/queue-sql/resources/migrations/create_kinetis_queue_jobs_table.{$dialect}.php.stub",
        ] as $stub) {
            /** @var Migration $migration */
            $migration = require $stub;
            $migration->up($link);
        }

        $link->execute('CREATE TABLE workflow_test_effects (name VARCHAR(64) NOT NULL)');
    }
}
