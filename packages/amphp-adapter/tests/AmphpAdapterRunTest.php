<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Closure;
use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\ProcessSupervisor\ServerConfig;
use Kinetis\ProcessSupervisor\Supervisor;
use Kinetis\AmphpAdapter\Tests\Support\InheritedServerSocketFactory;
use Kinetis\Http\TrustedProxies;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;
use function Amp\Socket\connect;

/**
 * AmphpAdapter::run() in this process, over a real listening socket:
 * it reports ready, serves, and on `SIGTERM` drains. Each test runs in a
 * process of its own, since the signal goes to the process.
 */
final class AmphpAdapterRunTest extends TestCase
{
    /**
     * A request still in flight when `SIGTERM` arrives gets its response
     * before run() returns; a request amphp cannot parse gets the
     * Kinetis error body.
     */
    #[RunInSeparateProcess]
    public function test_it_serves_until_sigterm_and_finishes_the_request_in_flight(): void
    {
        $readyBeforeRequest = null;
        $ready = false;
        $finishedAt = null;
        $responses = [];

        [$log, $stoppedAt] = self::serve(
            1.0,
            static function () use (&$ready): void {
                $ready = true;
            },
            static function () use (&$ready, &$readyBeforeRequest, &$finishedAt): ResponseInterface {
                $readyBeforeRequest = $ready;
                posix_kill(getmypid(), \SIGTERM);
                delay(0.2);
                $finishedAt = hrtime(true);

                return new Response(200, [], 'finished');
            },
            static function (string $address) use (&$responses): void {
                $responses['malformed'] = self::exchange($address, "NOT HTTP\r\n\r\n");
                $responses['in flight'] = self::exchange($address, "GET /slow HTTP/1.1\r\nHost: example.com\r\nConnection: close\r\n\r\n");
            },
        );

        self::assertTrue($readyBeforeRequest, 'the server reports ready once it accepts');
        self::assertLessThan($stoppedAt, $finishedAt, 'run() returned before the request in flight finished');
        // amphp answers a request line it cannot read as HTTP/1.0.
        self::assertStringStartsWith('HTTP/1.0 400 Bad Request', $responses['malformed']);
        self::assertStringContainsString("\r\ncontent-type: application/json\r\n", $responses['malformed']);
        self::assertStringEndsWith("\r\n\r\n{\"error\":\"Bad Request\"}", $responses['malformed']);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $responses['in flight']);
        self::assertStringEndsWith("\r\n\r\nfinished", $responses['in flight']);
        self::assertStringNotContainsString('APP_SHUTDOWN_TIMEOUT', $log);
    }

    /**
     * The drain waits no longer than the shutdown timeout for a request
     * that does not finish, and says so.
     */
    #[RunInSeparateProcess]
    public function test_a_request_still_running_after_the_shutdown_timeout_is_left_behind(): void
    {
        $start = hrtime(true);

        [$log, $stoppedAt] = self::serve(
            0.1,
            static function (): void {},
            static function (): ResponseInterface {
                posix_kill(getmypid(), \SIGTERM);
                delay(5.0);

                return new Response(200);
            },
            static function (string $address): void {
                async(static fn () => self::exchange($address, "GET / HTTP/1.1\r\nHost: example.com\r\n\r\n"))->ignore();
            },
        );

        self::assertLessThan(2.0, ($stoppedAt - $start) / 1e9, 'run() waited for the request past the timeout');
        self::assertStringContainsString('In-flight requests did not finish within APP_SHUTDOWN_TIMEOUT (0.1 s); shutting down.', $log);
    }

    /**
     * Runs an adapter over a fresh listener until it stops, with $client
     * started on the loop against its address.
     *
     * @param Closure(): void $ready
     * @param Closure(): ResponseInterface $handler
     * @param Closure(string): void $client
     *
     * @return array{string, int} the error log, and the hrtime() at which run() returned
     */
    private static function serve(float $shutdownTimeout, Closure $ready, Closure $handler, Closure $client): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'kinetis-amphp-run-');
        ini_set('error_log', $log);

        try {
            $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));
            $address = (string) stream_socket_get_name($listener, false);
            $adapter = new AmphpAdapter(
                TrustedProxies::fromList([]),
                new InheritedServerSocketFactory($listener),
                $address,
                new ServerConfig(host: '127.0.0.1', port: 0, shutdownTimeout: $shutdownTimeout),
                $ready,
            );

            $failure = null;
            $exchanges = async(static function () use ($client, $address, &$failure): void {
                try {
                    $client($address);
                } catch (Throwable $e) {
                    // Stops the server, which no request would stop now.
                    $failure = $e;
                    posix_kill(getmypid(), \SIGTERM);
                }
            });
            $adapter->run($handler);
            $stoppedAt = hrtime(true);
            // The server has stopped; what it sent may still be unread.
            $exchanges->await();

            if ($failure !== null) {
                throw $failure;
            }

            return [(string) file_get_contents($log), $stoppedAt];
        } finally {
            @unlink($log);
        }
    }

    /** Sends $request on a connection of its own and returns all the server sent back. */
    private static function exchange(string $address, string $request): string
    {
        $socket = connect('tcp://' . $address);
        $socket->write($request);

        return buffer($socket);
    }
}
