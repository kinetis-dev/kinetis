<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration;

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use Kinetis\HttpServer\Tests\Support\Wire;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Static files from a real server process on the native event loop: the
 * extension's driver through the monorepo's eventloop-revolt-bridge,
 * prepended before the autoloader, and the files read through ext-eio.
 * Skipped where either extension or the bridge is missing.
 */
final class StaticFilesTest extends TestCase
{
    private const string CACHE_CONTROL = '/assets/=public, max-age=31536000, immutable;/assets/ext/=no-cache';

    /** Bytes of the file a stalled or departing client asks for: more than loopback buffers hold. */
    private const int LARGE = 64 * 1024 * 1024;

    private static ?TestProject $project = null;

    private static ?ServerProcess $server = null;

    public static function setUpBeforeClass(): void
    {
        if (!\extension_loaded('eio') || !\extension_loaded('kinetis_eventloop') || !is_file(self::bridge())) {
            self::markTestSkipped('Needs ext-eio, ext-kinetis_eventloop and the monorepo\'s eventloop-revolt-bridge.');
        }

        self::$project = TestProject::create();
        $root = self::$project->root;
        mkdir("{$root}/public/assets/ext", recursive: true);
        mkdir("{$root}/ini");
        file_put_contents("{$root}/ini/bridge.ini", 'auto_prepend_file=' . self::bridge() . "\n");
        file_put_contents("{$root}/secret.js", 'outside-secret');
        file_put_contents("{$root}/public/index.php", '<?php echo "source";');
        file_put_contents("{$root}/public/assets/app.js", 'console.log(1);');
        file_put_contents("{$root}/public/assets/ext/bundle.js", 'bundle');
        file_put_contents("{$root}/public/assets/digits.txt", '0123456789');
        file_put_contents("{$root}/public/assets/large.txt", str_repeat('l', self::LARGE));

        self::$server = self::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
        self::$project?->remove();
        self::$project = null;
    }

    public function test_the_server_runs_on_the_native_event_loop_with_the_eio_driver(): void
    {
        $response = Wire::request(self::server()->hostPort, 'GET', '/loop');
        /** @var array{driver: string} $body */
        $body = json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('Kinetis\EventLoop\Driver\NativeDriver', $body['driver']);
    }

    public function test_a_file_is_served_with_its_validators_and_the_longest_prefix(): void
    {
        $hostPort = self::server()->hostPort;
        $mtime = (int) filemtime(self::root() . '/public/assets/app.js');
        $etag = 'W/"f-' . dechex($mtime) . '"';

        [$app, $bundle, $notModified, $range] = Wire::keepAlive($hostPort, [
            self::get('/assets/app.js'),
            self::get('/assets/ext/bundle.js'),
            self::get('/assets/app.js', ["If-None-Match: {$etag}"]),
            self::get('/assets/digits.txt', ['Range: bytes=-3']),
        ]);

        self::assertSame([200, 'console.log(1);'], [$app->status, $app->body]);
        self::assertSame(['text/javascript; charset=utf-8'], $app->header('Content-Type'));
        self::assertSame(['public, max-age=31536000, immutable'], $app->header('Cache-Control'));
        self::assertSame([$etag], $app->header('ETag'));
        self::assertSame(['nosniff'], $app->header('X-Content-Type-Options'));
        self::assertSame(['no-cache'], $bundle->header('Cache-Control'));
        self::assertSame([304, ''], [$notModified->status, $notModified->body]);
        self::assertSame([], $notModified->header('Content-Length'));
        self::assertSame([206, '789', ['bytes 7-9/10']], [$range->status, $range->body, $range->header('Content-Range')]);
    }

    public function test_paths_out_of_the_root_and_php_sources_reach_the_application(): void
    {
        $hostPort = self::server()->hostPort;

        foreach (['/..%2fsecret.js', '/%2e%2e/secret.js', '/../secret.js', '/assets/..%2f..%2f..%2f..%2f..%2fetc/passwd', '/index.php'] as $target) {
            $response = Wire::request($hostPort, 'GET', $target);

            self::assertSame(404, $response->status, $target);
            self::assertStringNotContainsString('outside-secret', $response->body, $target);
            self::assertStringNotContainsString('root:', $response->body, $target);
            self::assertStringNotContainsString('source', $response->body, $target);
        }
    }

    public function test_a_post_to_a_file_reaches_the_application(): void
    {
        $response = Wire::request(self::server()->hostPort, 'POST', '/assets/app.js');

        self::assertNotSame(200, $response->status);
        self::assertStringNotContainsString('console.log', $response->body);
    }

    /**
     * A client that stops reading a large file is closed at
     * APP_WRITE_TIMEOUT, another client is answered meanwhile, and the
     * process holds no more descriptors afterwards than before.
     */
    public function test_a_stalled_client_is_closed_and_leaves_no_descriptor_behind(): void
    {
        $hostPort = self::server()->hostPort;
        $pid = self::pid();
        $before = self::descriptors($pid);

        $stalled = self::open($hostPort);
        fwrite($stalled, self::get('/assets/large.txt'));
        usleep(200_000);

        $other = Wire::request($hostPort, 'GET', '/assets/app.js');
        self::assertSame('console.log(1);', $other->body, 'another client waited behind the stalled one');
        self::assertGreaterThan($before, self::descriptors($pid), 'the stalled request holds its connection and its file');

        self::assertTrue(self::settles(static fn (): bool => self::descriptors($pid) === $before, 5.0), 'the stalled connection or its file is still open');
        fclose($stalled);
    }

    /**
     * A file truncated while it is sent ends the connection: fewer bytes
     * than declared, only the file's own bytes, then the end, and no
     * response to the request pipelined behind it.
     */
    public function test_a_file_truncated_while_it_is_sent_ends_the_connection_without_foreign_bytes(): void
    {
        $path = self::root() . '/public/assets/shrinking.txt';
        file_put_contents($path, str_repeat('s', self::LARGE));
        $socket = self::open(self::server()->hostPort);

        fwrite($socket, self::get('/assets/shrinking.txt') . self::get('/assets/app.js'));
        $wire = '';

        while (!str_contains($wire, "\r\n\r\n")) {
            $wire .= (string) fread($socket, 65_536);
        }

        $handle = fopen($path, 'r+');
        self::assertIsResource($handle);
        ftruncate($handle, 10);
        fclose($handle);

        [$head, $body] = explode("\r\n\r\n", $wire, 2);
        $received = \strlen($body);
        // Checked as it arrives: a body past the file's own bytes could be
        // as large as the declared length.
        $foreign = strspn($body, 's') !== $received;

        while (!feof($socket)) {
            $chunk = fread($socket, 1_048_576);

            if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                self::fail('The connection did not end after the file shrank.');
            }

            $foreign = $foreign || strspn($chunk, 's') !== \strlen($chunk);
            $received += \strlen($chunk);

            if ($foreign) {
                break;
            }
        }

        fclose($socket);

        self::assertStringContainsString('Content-Length: ' . self::LARGE . "\r\n", $head);
        self::assertFalse($foreign, 'bytes the file never held were sent as its body');
        self::assertLessThan(self::LARGE, $received);
    }

    /**
     * A client that leaves mid-file releases its connection and file at
     * once, and a drain afterwards has nothing left to wait for.
     */
    public function test_a_client_leaving_mid_file_is_forgotten_and_the_drain_completes(): void
    {
        $server = self::start(['APP_SHUTDOWN_TIMEOUT' => '20']);

        try {
            $pid = self::pid($server);
            $before = self::descriptors($pid);
            $socket = self::open($server->hostPort);
            fwrite($socket, self::get('/assets/large.txt'));
            self::assertNotSame('', (string) fread($socket, 65_536));
            fclose($socket);

            self::assertTrue(self::settles(static fn (): bool => self::descriptors($pid) === $before, 5.0), 'the departed connection or its file is still open');

            $signalled = microtime(true);
            $server->signal(\SIGTERM);
            self::assertSame(0, $server->waitForExit(10.0));
            self::assertLessThan(5.0, microtime(true) - $signalled, 'the drain waited for a request whose client had left');
        } finally {
            $server->stop();
        }
    }

    /**
     * @param array<string, string> $env
     */
    private static function start(array $env = []): ServerProcess
    {
        return ServerProcess::start((self::$project ?? throw new RuntimeException('The project is not set up.'))->binary(), [
            'APP_ENV' => 'production',
            'APP_LOCALE' => 'en',
            'APP_LOCALES' => 'en,fr,de',
            'APP_CORES' => '1',
            'APP_WRITE_TIMEOUT' => '1',
            'APP_STATIC_ROOT' => 'public',
            'APP_STATIC_CACHE_CONTROL' => self::CACHE_CONTROL,
            // An empty entry keeps the compiled-in scan directory.
            'PHP_INI_SCAN_DIR' => ':' . self::root() . '/ini',
            ...$env,
        ]);
    }

    /**
     * @param list<string> $headers
     */
    private static function get(string $target, array $headers = []): string
    {
        return "GET {$target} HTTP/1.1\r\nHost: localhost\r\n" . implode('', array_map(static fn (string $line): string => "{$line}\r\n", $headers)) . "\r\n";
    }

    /** The server process serving $server's connections. */
    private static function pid(?ServerProcess $server = null): int
    {
        $response = Wire::request(($server ?? self::server())->hostPort, 'GET', '/loop');
        /** @var array{pid: int} $body */
        $body = json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        // The health and /loop connections close on their own.
        usleep(100_000);

        return $body['pid'];
    }

    private static function descriptors(int $pid): int
    {
        $entries = scandir("/proc/{$pid}/fd");

        if ($entries === false) {
            throw new RuntimeException("Cannot list the descriptors of {$pid}.");
        }

        return \count($entries);
    }

    /**
     * @param \Closure(): bool $condition
     */
    private static function settles(\Closure $condition, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(50_000);
        }

        return $condition();
    }

    /** @return resource */
    private static function open(string $hostPort)
    {
        $socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, 5.0);

        if ($socket === false) {
            throw new RuntimeException("Could not connect to {$hostPort}: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 10);

        return $socket;
    }

    private static function bridge(): string
    {
        return \dirname(__DIR__, 3) . '/eventloop-revolt-bridge/src/aliases.php';
    }

    private static function root(): string
    {
        return (self::$project ?? throw new RuntimeException('The project is not set up.'))->root;
    }

    private static function server(): ServerProcess
    {
        return self::$server ?? throw new RuntimeException('The server is not running.');
    }
}
