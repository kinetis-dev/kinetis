<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use Kinetis\HttpServer\Tests\Conformance\HttpServerDriver;
use Kinetis\HttpServer\Tests\Support\Wire;
use Kinetis\Testing\Runtime\ResponseSpec;
use Kinetis\Testing\Runtime\RuntimeAdapterConformanceTestCase;
use Kinetis\Testing\Runtime\RuntimeAdapterDriver;
use Kinetis\Testing\Runtime\WireRequest;
use Kinetis\Testing\Runtime\WireResponse;
use LogicException;

/**
 * The shared adapter conformance suite against a real native server
 * process, plus the answers this server gives before the application.
 */
final class HttpServerConformanceTest extends RuntimeAdapterConformanceTestCase
{
    private static ?HttpServerDriver $driver = null;

    public static function setUpBeforeClass(): void
    {
        self::$driver = HttpServerDriver::create();
        self::$driver->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$driver?->stop();
        self::$driver = null;
    }

    #[\Override]
    protected function driver(): RuntimeAdapterDriver
    {
        return self::$driver ?? throw new LogicException('driver not started');
    }

    /**
     * The handler's failure becomes a 500 carrying nothing from it, and
     * the same process answers the next request.
     */
    public function test_a_handler_exception_is_a_safe_500_and_the_process_keeps_serving(): void
    {
        $baseline = $this->dispatchOk();
        $failed = Wire::request(self::$driver?->server()->hostPort ?? '', 'GET', '/__conformance/throw');
        $recovered = $this->dispatchOk();

        self::assertSame(500, $failed->status);
        self::assertStringNotContainsString('SENSITIVE_INTERNAL_DETAIL', $failed->body);
        self::assertSame($baseline->header('X-Conformance-Worker-Pid'), $recovered->header('X-Conformance-Worker-Pid'));
    }

    /**
     * Requests the server refuses before the application answer with
     * the Kinetis JSON error body.
     */
    public function test_a_request_the_driver_cannot_parse_gets_a_kinetis_shaped_error(): void
    {
        $hostPort = self::$driver?->server()->hostPort ?? '';

        $missingHost = Wire::parse(Wire::exchange($hostPort, "GET / HTTP/1.1\r\nConnection: close\r\n\r\n")[0]);
        $tooLarge = Wire::parse(Wire::exchange(
            $hostPort,
            "GET / HTTP/1.1\r\nHost: {$hostPort}\r\nX-Big: " . str_repeat('a', 200_000) . "\r\nConnection: close\r\n\r\n",
        )[0]);

        self::assertSame(400, $missingHost->status);
        self::assertSame('{"error":"Bad Request"}', $missingHost->body);
        self::assertSame(['application/json'], $missingHost->header('Content-Type'));
        self::assertSame(431, $tooLarge->status);
        self::assertSame('{"error":"Request Header Fields Too Large"}', $tooLarge->body);
    }

    private function dispatchOk(): WireResponse
    {
        $outcome = $this->driver()->dispatch(new WireRequest(), ResponseSpec::json(200, '{"ok":true}'));
        self::assertInstanceOf(WireResponse::class, $outcome->response);
        self::assertSame(200, $outcome->response->status);

        return $outcome->response;
    }
}
