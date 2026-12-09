<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration;

use Kinetis\AmphpAdapter\Tests\Integration\Support\TestProject;
use Kinetis\AmphpAdapter\Tests\Support\ServerProcess;
use Kinetis\AmphpAdapter\Tests\Support\Wire;
use mysqli;
use PHPUnit\Framework\TestCase;

/**
 * The runtime against a real MySQL server: the native driver chosen and
 * the whole pool opened at boot without any DB_DRIVER setting, and
 * transactions, connection leases and concurrently() correct while
 * many requests run on one process.
 *
 * Needs KINETIS_TEST_MYSQL_HOST (and optionally _PORT, _DATABASE,
 * _USER, _PASSWORD); skipped without it.
 */
final class DatabaseTest extends TestCase
{
    private const string SERVE = __DIR__ . '/Support/serve.php';

    private const int CORES = 2;

    private const int POOL = 4;

    private static ?TestProject $project = null;

    private static ?ServerProcess $server = null;

    public static function setUpBeforeClass(): void
    {
        if (getenv('KINETIS_TEST_MYSQL_HOST') === false) {
            self::markTestSkipped('Needs KINETIS_TEST_MYSQL_HOST.');
        }

        $db = self::mysql();
        $db->query('DROP TABLE IF EXISTS amphp_r11');
        $db->query('CREATE TABLE amphp_r11 (id INT AUTO_INCREMENT PRIMARY KEY, tag VARCHAR(32) NOT NULL, n INT NOT NULL)');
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
     * Every connection of every process is open once the server answers,
     * and none beyond them: APP_CORES x DB_MAX_CONNECTIONS.
     */
    public function test_every_process_opens_its_whole_pool_at_boot_and_no_more(): void
    {
        self::assertSame(self::CORES * self::POOL, self::serverConnections());
    }

    /**
     * Requests overlap on two processes: each opens a transaction on its
     * own Fiber, writes its own rows with suspensions in between, reads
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
        $pids = [];

        foreach (array_keys($tags) as $index => $tag) {
            $response = $results[$index]['response'];
            self::assertSame(200, $response->status, $response->body);
            /** @var array{tag: string, seenInTransaction: int, committed: int, concurrentEcho: string, concurrentSleep: int|string, pid: int} $body */
            $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

            self::assertSame($tag, $body['tag']);
            self::assertSame(3, $body['seenInTransaction'], "{$tag} sees exactly its own uncommitted rows");
            self::assertSame($tags[$tag] ? 0 : 3, $body['committed'], "{$tag} after commit or rollback");
            self::assertSame($tag, $body['concurrentEcho']);
            self::assertSame(0, (int) $body['concurrentSleep']);
            $pids[$body['pid']] = true;
        }

        self::assertCount(self::CORES, $pids, 'both processes served requests');

        $db = self::mysql();
        $stored = $db->query('SELECT tag, COUNT(*) AS c FROM amphp_r11 GROUP BY tag')->fetch_all(MYSQLI_ASSOC);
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
     * Latency of short queries under concurrency on one process: the
     * native driver's poll loop blocks the loop for up to 1 ms while a
     * query is pending. The numbers go to KINETIS_TEST_MEASUREMENTS when
     * set; nothing here asserts a speed.
     */
    public function test_measure_short_query_latency_under_concurrency(): void
    {
        $server = self::start(1, 8);
        $lines = [];

        try {
            foreach ([['/pid', 1], ['/pid', 200], ['/db/sleep?ms=0', 1], ['/db/sleep?ms=0', 50], ['/db/sleep?ms=0', 200], ['/db/sleep?ms=5', 200]] as [$path, $concurrency]) {
                $raws = array_fill(0, $concurrency, Wire::raw($server->hostPort, 'GET', $path));
                $started = microtime(true);
                $results = Wire::concurrently($server->hostPort, $raws, 60.0);
                $elapsed = microtime(true) - $started;
                $latencies = array_column($results, 'seconds');
                sort($latencies);

                foreach ($results as $result) {
                    self::assertSame(200, $result['response']->status);
                }

                $lines[] = sprintf(
                    '%-18s concurrency %3d: total %7.1f ms, %7.0f req/s, p50 %6.1f ms, p95 %6.1f ms',
                    $path,
                    $concurrency,
                    $elapsed * 1000,
                    $concurrency / $elapsed,
                    $latencies[intdiv(count($latencies), 2)] * 1000,
                    $latencies[(int) floor(count($latencies) * 0.95) - ($concurrency > 1 ? 1 : 0)] * 1000,
                );
            }
        } finally {
            $server->stop();
        }

        $file = getenv('KINETIS_TEST_MEASUREMENTS');

        if (is_string($file) && $file !== '') {
            file_put_contents($file, implode("\n", $lines) . "\n");
        }

        self::assertCount(6, $lines);
    }

    private static function start(int $cores, int $pool): ServerProcess
    {
        return ServerProcess::start(self::SERVE, [
            'KINETIS_TEST_PROJECT_ROOT' => self::$project?->root ?? '',
            'APP_ENV' => 'production',
            'APP_CORES' => (string) $cores,
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) getenv('KINETIS_TEST_MYSQL_HOST'),
            'DB_PORT' => (string) (getenv('KINETIS_TEST_MYSQL_PORT') ?: '3306'),
            'DB_NAME' => (string) (getenv('KINETIS_TEST_MYSQL_DATABASE') ?: 'kinetis'),
            'DB_USER' => (string) (getenv('KINETIS_TEST_MYSQL_USER') ?: 'kinetis'),
            'DB_PASSWORD' => (string) (getenv('KINETIS_TEST_MYSQL_PASSWORD') ?: 'kinetis'),
            'DB_MAX_CONNECTIONS' => (string) $pool,
        ]);
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new \RuntimeException('The server is not running.');
    }

    private static function mysql(): mysqli
    {
        return new mysqli(
            (string) getenv('KINETIS_TEST_MYSQL_HOST'),
            (string) (getenv('KINETIS_TEST_MYSQL_USER') ?: 'kinetis'),
            (string) (getenv('KINETIS_TEST_MYSQL_PASSWORD') ?: 'kinetis'),
            (string) (getenv('KINETIS_TEST_MYSQL_DATABASE') ?: 'kinetis'),
            (int) (getenv('KINETIS_TEST_MYSQL_PORT') ?: 3306),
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
