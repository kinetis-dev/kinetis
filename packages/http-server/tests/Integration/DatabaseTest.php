<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration;

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use Kinetis\HttpServer\Tests\Support\Wire;
use mysqli;
use PHPUnit\Framework\TestCase;

/**
 * The runtime against a real MySQL server: the native driver chosen and
 * the whole pool opened at boot without any DB_DRIVER setting, and
 * transactions, connection leases and concurrently() correct while
 * many requests run on one process.
 *
 * Needs MYSQL_HOST (and optionally MYSQL_PORT, MYSQL_DATABASE,
 * MYSQL_USER, MYSQL_PASSWORD), the variables the repository's other
 * database suites read; skipped without it.
 */
final class DatabaseTest extends TestCase
{
    private const int CORES = 2;

    private const int POOL = 4;

    private static ?TestProject $project = null;

    private static ?ServerProcess $server = null;

    public static function setUpBeforeClass(): void
    {
        if (getenv('MYSQL_HOST') === false) {
            self::markTestSkipped('Needs MYSQL_HOST.');
        }

        $db = self::mysql();
        $db->query('DROP TABLE IF EXISTS http_server_r11');
        $db->query('CREATE TABLE http_server_r11 (id INT AUTO_INCREMENT PRIMARY KEY, tag VARCHAR(32) NOT NULL, n INT NOT NULL)');
        $db->close();

        self::$project = TestProject::create();
        self::$server = self::start(self::CORES, self::POOL);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        self::$project?->remove();
        self::$project = null;
    }

    /**
     * Every process opens its whole pool at boot, and none beyond it:
     * APP_CORES x DB_MAX_CONNECTIONS. The server answers once its first
     * process is ready, so the count is read until every process has
     * opened its pool.
     */
    public function test_every_process_opens_its_whole_pool_at_boot_and_no_more(): void
    {
        $deadline = microtime(true) + 10.0;
        $connections = self::serverConnections();

        while ($connections < self::CORES * self::POOL && microtime(true) < $deadline) {
            usleep(100_000);
            $connections = self::serverConnections();
        }

        self::assertSame(self::CORES * self::POOL, $connections);
    }

    /**
     * Requests overlap on the server's processes: each opens a transaction
     * on its own Fiber, writes its own rows with suspensions in between, reads
     * them back inside the transaction, commits or rolls back, and then
     * runs two queries concurrently on pooled connections of their own.
     */
    public function test_concurrent_requests_keep_their_own_transactions_and_results(): void
    {
        $hostPort = self::server()->hostPort;
        $tags = [];
        $raws = [];

        for ($i = 0; $i < 24; $i++) {
            $tag = "t{$i}";
            $rollback = $i % 3 === 0;
            $tags[$tag] = $rollback;
            $raws[] = Wire::raw($hostPort, 'GET', "/db?tag={$tag}&rows=3&rollback=" . ($rollback ? '1' : '0'));
        }

        $results = Wire::concurrently($hostPort, $raws);

        foreach (array_keys($tags) as $index => $tag) {
            $response = $results[$index]['response'];
            self::assertSame(200, $response->status, $response->body);
            /** @var array{tag: string, seenInTransaction: int, committed: int, concurrentEcho: string, concurrentSleep: int|string} $body */
            $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

            self::assertSame($tag, $body['tag']);
            self::assertSame(3, $body['seenInTransaction'], "{$tag} sees exactly its own uncommitted rows");
            self::assertSame($tags[$tag] ? 0 : 3, $body['committed'], "{$tag} after commit or rollback");
            self::assertSame($tag, $body['concurrentEcho']);
            self::assertSame(0, (int) $body['concurrentSleep']);
        }

        $db = self::mysql();
        $stored = $db->query('SELECT tag, COUNT(*) AS c FROM http_server_r11 GROUP BY tag')->fetch_all(MYSQLI_ASSOC);
        $db->close();

        $expected = [];

        foreach ($tags as $tag => $rollback) {
            if (!$rollback) {
                $expected[$tag] = 3;
            }
        }

        $actual = array_column($stored, 'c', 'tag');
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, array_map(intval(...), $actual));
        self::assertSame(self::CORES * self::POOL, self::serverConnections(), 'the pools never grew past their budget');
    }

    /**
     * A controller that throws with a transaction open: the request is a
     * 500, its write is rolled back, and no pooled connection carries the
     * transaction on. A leaked one would be committed by the next BEGIN
     * on that connection, which MySQL does implicitly, so the requests
     * that follow lease every pooled connection and open a transaction on
     * each.
     */
    public function test_a_controller_that_throws_inside_a_transaction_leaves_nothing_behind(): void
    {
        $hostPort = self::server()->hostPort;
        $raws = [];

        for ($i = 0; $i < self::CORES * self::POOL; $i++) {
            $raws[] = Wire::raw($hostPort, 'GET', "/db/throw?tag=thrown{$i}");
        }

        foreach (Wire::concurrently($hostPort, $raws) as $result) {
            self::assertSame(500, $result['response']->status);
        }

        $raws = [];

        for ($i = 0; $i < 3 * self::CORES * self::POOL; $i++) {
            $raws[] = Wire::raw($hostPort, 'GET', "/db?tag=after{$i}&rows=1&rollback=0");
        }

        foreach (Wire::concurrently($hostPort, $raws) as $index => $result) {
            $response = $result['response'];
            self::assertSame(200, $response->status, $response->body);
            /** @var array{tag: string, seenInTransaction: int, committed: int} $body */
            $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(["after{$index}", 1, 1], [$body['tag'], $body['seenInTransaction'], $body['committed']]);
        }

        $db = self::mysql();
        $thrown = $db->query("SELECT COUNT(*) AS c FROM http_server_r11 WHERE tag LIKE 'thrown%'")?->fetch_assoc();
        $db->query("DELETE FROM http_server_r11 WHERE tag LIKE 'thrown%' OR tag LIKE 'after%'");
        $db->close();

        self::assertSame(0, (int) ($thrown['c'] ?? -1), 'a thrown request\'s write was committed');
        // The abandoned transaction's connection is discarded, so the
        // server rolls its work back, and reopened when a request finds
        // its pool short.
        self::assertLessThanOrEqual(self::CORES * self::POOL, self::serverConnections(), 'the pools grew past their budget');
    }

    /**
     * Writing and reading requests overlap on one process with read
     * replicas: a GET that writes moves to the primary from its write on,
     * and every GET that only reads keeps reading the replica, before and
     * after the writes around it. Needs MYSQL_REPLICA_HOST, a second
     * server on MYSQL_PORT; skipped without it.
     */
    public function test_a_request_that_writes_never_moves_an_overlapping_reader_off_the_replica(): void
    {
        $replica = getenv('MYSQL_REPLICA_HOST');

        if ($replica === false) {
            self::markTestSkipped('Needs MYSQL_REPLICA_HOST.');
        }

        foreach ([(string) getenv('MYSQL_HOST') => 'primary', $replica => 'replica'] as $host => $marker) {
            $db = self::mysql($host);
            $db->query('DROP TABLE IF EXISTS http_server_replica_markers');
            $db->query('DROP TABLE IF EXISTS http_server_replica_writes');
            $db->query('CREATE TABLE http_server_replica_markers (id INT PRIMARY KEY, server VARCHAR(16) NOT NULL)');
            $db->query('CREATE TABLE http_server_replica_writes (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(16) NOT NULL)');
            $db->query("INSERT INTO http_server_replica_markers (id, server) VALUES (1, '{$marker}')");
            $db->close();
        }

        $server = self::start(1, self::POOL, ['DB_READ_HOSTS' => $replica]);

        try {
            $raws = [];

            for ($i = 0; $i < 16; $i++) {
                $raws[] = Wire::raw($server->hostPort, 'GET', $i % 2 === 0 ? '/replica/write' : '/replica');
            }

            foreach (Wire::concurrently($server->hostPort, $raws) as $index => $result) {
                $response = $result['response'];
                self::assertSame(200, $response->status, $response->body);
                self::assertSame(
                    $index % 2 === 0 ? ['replica', 'primary'] : ['replica', 'replica'],
                    json_decode($response->body, true, flags: JSON_THROW_ON_ERROR),
                    $index % 2 === 0 ? 'the writer' : 'the reader',
                );
            }
        } finally {
            $server->stop();
        }
    }

    /**
     * @param array<string, string> $env
     */
    private static function start(int $cores, int $pool, array $env = []): ServerProcess
    {
        return ServerProcess::start((self::$project ?? throw new \RuntimeException('The project is not set up.'))->binary(), [
            'APP_ENV' => 'production',
            'APP_CORES' => (string) $cores,
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) getenv('MYSQL_HOST'),
            'DB_PORT' => (string) (getenv('MYSQL_PORT') ?: '3306'),
            'DB_NAME' => (string) (getenv('MYSQL_DATABASE') ?: 'testdb'),
            'DB_USER' => (string) (getenv('MYSQL_USER') ?: 'testuser'),
            'DB_PASSWORD' => (string) (getenv('MYSQL_PASSWORD') ?: 'testpass'),
            'DB_MAX_CONNECTIONS' => (string) $pool,
        ] + $env);
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new \RuntimeException('The server is not running.');
    }

    private static function mysql(?string $host = null): mysqli
    {
        return new mysqli(
            $host ?? (string) getenv('MYSQL_HOST'),
            (string) (getenv('MYSQL_USER') ?: 'testuser'),
            (string) (getenv('MYSQL_PASSWORD') ?: 'testpass'),
            (string) (getenv('MYSQL_DATABASE') ?: 'testdb'),
            (int) (getenv('MYSQL_PORT') ?: 3306),
        );
    }

    /**
     * Connections the application user holds, this test's own excluded.
     */
    private static function serverConnections(): int
    {
        $db = self::mysql();
        $row = $db->query('SELECT COUNT(*) AS c FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), "@", 1) AND ID <> CONNECTION_ID()')?->fetch_assoc();
        $db->close();

        return (int) ($row['c'] ?? -1);
    }
}
