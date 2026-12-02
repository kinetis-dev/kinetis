<?php

declare(strict_types=1);

namespace Kinetis\Scheduler\Tests\Integration;

use Kinetis\Config\Config;
use Kinetis\DatabaseBridge\ConnectionFactory;
use Kinetis\Migrations\Migration;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use PHPUnit\Framework\TestCase;

/**
 * The environment gate and the DB_* keys for the integration servers:
 * MYSQL_HOST for the MySQL family, POSTGRES_HOST for Postgres. A test
 * whose server is not configured is skipped.
 */
final class Backend
{
    // Never instantiated — every method here is static.
    private function __construct() {}

    /**
     * A link with the native asynchronous driver, so two schedulers in
     * one process overlap on the event loop the way two replicas do.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    public static function link(string $dialect): MysqlLink|PostgresLink
    {
        return ConnectionFactory::fromConfig(new Config(self::keys($dialect)), driver: 'native');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @return array<string, string>
     */
    public static function keys(string $dialect): array
    {
        $prefix = $dialect === 'mysql' ? 'MYSQL' : 'POSTGRES';
        $host = getenv("{$prefix}_HOST");

        if ($host === false) {
            TestCase::markTestSkipped("{$prefix}_HOST is not set — real-backend tests are environment-gated.");
        }

        return [
            'DB_CONNECTION' => $dialect,
            'DB_HOST' => $host,
            'DB_PORT' => getenv("{$prefix}_PORT") ?: ($dialect === 'mysql' ? '3306' : '5432'),
            'DB_NAME' => getenv("{$prefix}_DATABASE") ?: 'testdb',
            'DB_USER' => getenv("{$prefix}_USER") ?: 'testuser',
            'DB_PASSWORD' => getenv("{$prefix}_PASSWORD") ?: 'testpass',
        ];
    }

    /**
     * Recreates a table from a shipped migration stub, so the stubs
     * themselves are what the tests run against.
     */
    public static function migrate(MysqlLink|PostgresLink $link, string $stubDirectory, string $table): void
    {
        $dialect = $link instanceof MysqlLink ? 'mysql' : 'pgsql';
        $link->execute("DROP TABLE IF EXISTS {$table}");

        /** @var Migration $migration */
        $migration = require "{$stubDirectory}/create_{$table}_table.{$dialect}.php.stub";
        $migration->up($link);
    }

    public static function claimStubs(): string
    {
        return \dirname(__DIR__, 2) . '/resources/migrations';
    }
}
