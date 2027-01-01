<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Integration;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\DatabaseBridge\OrmMetadata;
use Kinetis\DatabaseBridge\PackageBootstrap;
use Kinetis\DatabaseBridge\Tests\Fixtures\InMemoryLogger;
use Kinetis\DatabaseBridge\Tests\Fixtures\Replicas\Marker;
use Kinetis\DatabaseBridge\Tests\Fixtures\Replicas\MarkerController;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Persistence\Exception\ConnectionException;
use mysqli;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Read replicas against two real servers per dialect, a primary and a
 * replica, each holding one replica_markers row naming itself, so every
 * read reports the server it reached. Two host names of one server could
 * not tell the two apart.
 *
 * Needs MYSQL_HOST and MYSQL_REPLICA_HOST, POSTGRES_HOST and
 * POSTGRES_REPLICA_HOST (and optionally MYSQL_PORT, POSTGRES_PORT, and the
 * *_DATABASE, *_USER and *_PASSWORD variables the repository's other
 * database suites read), the replica on the primary's port; skipped
 * without them. KINETIS_UNREACHABLE_HOST (10.255.255.1 by default) is a
 * host no connection reaches.
 */
final class ReadReplicaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        foreach (['MYSQL_HOST', 'MYSQL_REPLICA_HOST', 'POSTGRES_HOST', 'POSTGRES_REPLICA_HOST'] as $key) {
            if (getenv($key) === false) {
                self::markTestSkipped("Needs {$key}.");
            }
        }

        foreach (['MYSQL_HOST' => 'primary', 'MYSQL_REPLICA_HOST' => 'replica'] as $key => $server) {
            $db = self::mysql((string) getenv($key));
            $db->query('DROP TABLE IF EXISTS replica_markers');
            $db->query('DROP TABLE IF EXISTS replica_writes');
            $db->query('CREATE TABLE replica_markers (id INT PRIMARY KEY, server VARCHAR(16) NOT NULL)');
            $db->query('CREATE TABLE replica_writes (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(16) NOT NULL)');
            $db->query("INSERT INTO replica_markers (id, server) VALUES (1, '{$server}')");
            $db->close();
        }

        foreach (['POSTGRES_HOST' => 'primary', 'POSTGRES_REPLICA_HOST' => 'replica'] as $key => $server) {
            $db = self::postgres((string) getenv($key));
            pg_query($db, 'DROP TABLE IF EXISTS replica_markers');
            pg_query($db, 'DROP TABLE IF EXISTS replica_writes');
            pg_query($db, 'CREATE TABLE replica_markers (id INT PRIMARY KEY, server VARCHAR(16) NOT NULL)');
            pg_query($db, 'CREATE TABLE replica_writes (id SERIAL PRIMARY KEY, note VARCHAR(16) NOT NULL)');
            pg_query($db, "INSERT INTO replica_markers (id, server) VALUES (1, '{$server}')");
            pg_close($db);
        }
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql', 'native'|'pdo'}>
     */
    public static function connections(): iterable
    {
        foreach (['mysql', 'pgsql'] as $dialect) {
            foreach (['native', 'pdo'] as $driver) {
                yield "{$dialect} {$driver}" => [$dialect, $driver];
            }
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('connections')]
    public function test_safe_requests_read_the_replica_until_they_write_and_unsafe_ones_the_primary(string $dialect, string $driver): void
    {
        $kernel = self::kernel(self::config($dialect, $driver));

        self::assertSame(['read' => 'replica'], self::call($kernel, 'GET', '/marker'));
        self::assertSame(['read' => 'replica'], self::call($kernel, 'QUERY', '/marker'));
        self::assertSame(['read' => 'primary'], self::call($kernel, 'POST', '/marker'));
        self::assertSame(['before' => 'replica', 'after' => 'primary'], self::call($kernel, 'GET', '/marker/after-write'));
        self::assertSame(['raw' => 'primary', 'after' => 'primary'], self::call($kernel, 'GET', '/marker/raw'));
        self::assertSame(['entity' => 'replica'], self::call($kernel, 'GET', '/marker/entity'));
        self::assertSame(['read' => 'replica'], self::call($kernel, 'GET', '/marker'), 'the next request reads the replica again');
    }

    /**
     * A replica that cannot be reached at boot is down: reads fall back to
     * the primary with no connect attempt while its cooldown holds, which
     * DB_CONNECT_TIMEOUT=1 makes measurable.
     *
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('boundedConnects')]
    public function test_with_the_primary_fallback_an_unreachable_replica_costs_no_request_a_connect(string $dialect, string $driver): void
    {
        $logger = new InMemoryLogger();
        $started = microtime(true);
        $kernel = self::kernel(['DB_READ_HOSTS' => self::unreachable(), 'DB_WARM_CONNECTIONS' => '1'] + self::config($dialect, $driver), $logger);
        self::assertGreaterThan(0.5, microtime(true) - $started, 'the boot tried the replica');
        self::assertSame('warning', $logger->records[0]['level'] ?? null);

        foreach (['/marker', '/marker/entity'] as $path) {
            $started = microtime(true);
            $body = self::call($kernel, 'GET', $path);

            self::assertSame('primary', array_values($body)[0]);
            self::assertLessThan(0.5, microtime(true) - $started, "{$path} made a connect attempt inside the cooldown");
        }
    }

    /**
     * Without warming, the first read pays the one connect attempt and
     * falls back; the next read makes none.
     *
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('boundedConnects')]
    public function test_with_the_primary_fallback_the_first_failed_read_moves_to_the_primary(string $dialect, string $driver): void
    {
        $kernel = self::kernel(['DB_READ_HOSTS' => self::unreachable(), 'DB_WARM_CONNECTIONS' => '0'] + self::config($dialect, $driver));

        $started = microtime(true);
        self::assertSame(['read' => 'primary'], self::call($kernel, 'GET', '/marker'));
        self::assertGreaterThan(0.5, microtime(true) - $started, 'the first read tried the replica');

        $started = microtime(true);
        self::assertSame(['read' => 'primary'], self::call($kernel, 'GET', '/marker'));
        self::assertLessThan(0.5, microtime(true) - $started, 'a connect attempt inside the cooldown');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('boundedConnects')]
    public function test_with_the_fail_fallback_an_unreachable_replica_fails_the_boot(string $dialect, string $driver): void
    {
        $this->expectException(ConnectionException::class);

        self::kernel(['DB_READ_HOSTS' => self::unreachable(), 'DB_WARM_CONNECTIONS' => '1', 'DB_READ_FALLBACK' => 'fail'] + self::config($dialect, $driver));
    }

    /**
     * Once booted, a replica that became unreachable fails the safe
     * request's read, which never reaches the primary, and the next read
     * fails without a connect attempt.
     *
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('boundedConnects')]
    public function test_with_the_fail_fallback_a_read_on_an_unreachable_replica_fails(string $dialect, string $driver): void
    {
        $kernel = self::kernel(['DB_READ_HOSTS' => self::unreachable(), 'DB_WARM_CONNECTIONS' => '0', 'DB_READ_FALLBACK' => 'fail'] + self::config($dialect, $driver));

        self::assertSame(500, $kernel->handle(new ServerRequest('GET', '/marker'))->getStatusCode());

        $started = microtime(true);
        self::assertSame(500, $kernel->handle(new ServerRequest('GET', '/marker'))->getStatusCode());
        self::assertLessThan(0.5, microtime(true) - $started, 'a connect attempt inside the cooldown');
        self::assertSame(['read' => 'primary'], self::call($kernel, 'POST', '/marker'));
    }

    /**
     * Every connection but PDO PostgreSQL, whose connect to an unreachable
     * host waits out pdo_pgsql's own 30-second PDO::ATTR_TIMEOUT default,
     * which takes precedence over the DSN's connect_timeout.
     *
     * @return iterable<string, array{'mysql'|'pgsql', 'native'|'pdo'}>
     */
    public static function boundedConnects(): iterable
    {
        foreach (self::connections() as $name => $connection) {
            if ($name !== 'pgsql pdo') {
                yield $name => $connection;
            }
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     * @return array<string, string>
     */
    private static function config(string $dialect, string $driver): array
    {
        $prefix = $dialect === 'mysql' ? 'MYSQL' : 'POSTGRES';

        return [
            'DB_CONNECTION' => $dialect,
            'DB_HOST' => (string) getenv("{$prefix}_HOST"),
            'DB_PORT' => (string) (getenv("{$prefix}_PORT") ?: ($dialect === 'mysql' ? '3306' : '5432')),
            'DB_NAME' => (string) (getenv("{$prefix}_DATABASE") ?: 'testdb'),
            'DB_USER' => (string) (getenv("{$prefix}_USER") ?: 'testuser'),
            'DB_PASSWORD' => (string) (getenv("{$prefix}_PASSWORD") ?: 'testpass'),
            'DB_DRIVER' => $driver,
            'DB_CONNECT_TIMEOUT' => '1',
            'DB_MAX_CONNECTIONS' => '2',
            'DB_READ_HOSTS' => (string) getenv("{$prefix}_REPLICA_HOST"),
        ];
    }

    private static function unreachable(): string
    {
        return (string) (getenv('KINETIS_UNREACHABLE_HOST') ?: '10.255.255.1');
    }

    /**
     * @param array<string, string> $config
     */
    private static function kernel(array $config, ?LoggerInterface $logger = null): Kernel
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, $logger ?? new InMemoryLogger());
        $app->instance(OrmMetadata::class, OrmMetadata::fromArray(MetadataRegistry::fromClasses([Marker::class])->toArray()));
        new PackageBootstrap()->register($app, new Config($config));
        $app->boot();

        $router = new Router();
        $router->register(MarkerController::class);

        return new Kernel($app, $router);
    }

    /**
     * @return array<string, string>
     */
    private static function call(Kernel $kernel, string $method, string $path): array
    {
        $response = $kernel->handle(new ServerRequest($method, $path));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        /** @var array<string, string> */
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function mysql(string $host): mysqli
    {
        return new mysqli(
            $host,
            (string) (getenv('MYSQL_USER') ?: 'testuser'),
            (string) (getenv('MYSQL_PASSWORD') ?: 'testpass'),
            (string) (getenv('MYSQL_DATABASE') ?: 'testdb'),
            (int) (getenv('MYSQL_PORT') ?: 3306),
        );
    }

    private static function postgres(string $host): \PgSql\Connection
    {
        $connection = pg_connect(sprintf(
            'host=%s port=%d dbname=%s user=%s password=%s',
            $host,
            (int) (getenv('POSTGRES_PORT') ?: 5432),
            (string) (getenv('POSTGRES_DATABASE') ?: 'testdb'),
            (string) (getenv('POSTGRES_USER') ?: 'testuser'),
            (string) (getenv('POSTGRES_PASSWORD') ?: 'testpass'),
        ));

        if ($connection === false) {
            throw new \RuntimeException("Cannot connect to Postgres at {$host}.");
        }

        return $connection;
    }
}
