<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Migrations\Migration;
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\SqlConnectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The environment gate for the real-database tests: MYSQL_HOST for MySQL,
 * POSTGRES_HOST for Postgres. A test whose server is not configured is
 * skipped, so the default suite needs no database.
 */
final class Backend
{
    public const array TABLES = ['kinetis_neuron_run_index', 'kinetis_neuron_messages', 'kinetis_neuron_records'];

    private function __construct() {}

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        yield 'MySQL' => ['mysql'];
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
     * Recreates the three tables from the shipped stub, so the stubs are
     * what every test runs against.
     */
    public static function migrate(MysqlLink|PostgresLink $link): void
    {
        foreach (self::TABLES as $table) {
            $link->execute("DROP TABLE IF EXISTS {$table}");
        }

        $dialect = $link instanceof MysqlLink ? 'mysql' : 'pgsql';
        /** @var Migration $migration */
        $migration = require \dirname(__DIR__, 2) . "/resources/migrations/create_kinetis_neuron_tables.{$dialect}.php.stub";
        $migration->up($link);
    }
}
