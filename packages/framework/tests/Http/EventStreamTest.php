<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Generator;
use InvalidArgumentException;
use Kinetis\Http\EventStream;
use Kinetis\Http\ServerEvent;
use Kinetis\Http\StreamedResponse;
use Kinetis\Runtime\ClientConnectionInterface;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RuntimeException;

/**
 * The emitter runs against an output buffer that records every flush,
 * with a client connection the test turns gone, and sources that wait
 * through Revolt the way fiber-aware I/O does.
 */
final class EventStreamTest extends TestCase
{
    private const string PING = ": ping\n\n";

    /** @var list<string> */
    private array $log = [];

    private int $flushCount = 0;

    public function test_the_response_carries_the_event_stream_headers(): void
    {
        $response = EventStream::response([], $this->connection());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-cache', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));
    }

    public function test_each_event_is_written_as_one_flushed_frame(): void
    {
        $flushes = $this->emit(EventStream::response(
            [new ServerEvent('a', id: '1'), new ServerEvent("b\nc", event: 'x')],
            $this->connection(),
        ));

        self::assertSame(["id: 1\ndata: a\n\n", "event: x\ndata: b\ndata: c\n\n"], $flushes);
    }

    public function test_a_client_gone_after_a_write_stops_the_stream_and_ends_the_source(): void
    {
        $connection = $this->connection(goneAfterWrites: 2);

        $flushes = $this->emit(EventStream::response($this->source(5), $connection));

        self::assertSame(["data: 0\n\n", "data: 1\n\n"], $flushes);
        self::assertSame(['yield 0', 'yield 1', 'source finally', 'emitter returned'], $this->log);
    }

    public function test_a_source_waiting_longer_than_the_heartbeat_gets_pings_before_its_next_event(): void
    {
        $before = EventLoop::getIdentifiers();

        $flushes = $this->emit(EventStream::response(
            $this->source(2, wait: 0.25),
            $this->connection(),
            heartbeat: 0.05,
        ));

        self::assertSame("data: 0\n\n", $flushes[0]);
        self::assertSame("data: 1\n\n", end($flushes));
        $pings = array_slice($flushes, 1, -1);
        self::assertGreaterThanOrEqual(2, count($pings));
        self::assertSame([self::PING], array_values(array_unique($pings)));
        self::assertSame($before, EventLoop::getIdentifiers(), 'the heartbeat timer is cancelled');
    }

    public function test_no_heartbeat_is_written_when_the_source_never_waits(): void
    {
        $flushes = $this->emit(EventStream::response($this->source(3), $this->connection(), heartbeat: 0.001));

        self::assertNotContains(self::PING, $flushes);
    }

    /**
     * A ping is what reveals the departure while the source waits. The
     * wait itself runs to its end, and the event it produces is not
     * written.
     */
    public function test_a_client_gone_at_a_heartbeat_stops_the_stream_at_the_next_event(): void
    {
        $before = EventLoop::getIdentifiers();
        $connection = $this->connection(goneAfterWrites: 2);

        $flushes = $this->emit(EventStream::response(
            $this->source(5, wait: 0.2),
            $connection,
            heartbeat: 0.05,
        ));

        self::assertSame(["data: 0\n\n", self::PING], $flushes);
        self::assertSame(['yield 0', 'waited', 'yield 1', 'source finally', 'emitter returned'], $this->log);
        self::assertSame($before, EventLoop::getIdentifiers());
    }

    /**
     * The deadline is checked as each event arrives: every event the
     * source yields before it is written, and the first one yielded at or
     * after it is not and ends the stream. Yield times are measured from
     * the source's own start for the written events, which is no earlier
     * than the deadline's, and from before the stream was built for the
     * last one, which is no later, so neither bound depends on timer
     * precision.
     */
    public function test_the_stream_ends_once_max_duration_has_elapsed(): void
    {
        $started = microtime(true);
        /** @var list<float> $yieldedAt seconds since the source started */
        $yieldedAt = [];
        $lastYieldedAt = 0.0;

        $source = function () use (&$yieldedAt, &$lastYieldedAt, $started): Generator {
            $sourceStarted = microtime(true);

            try {
                for ($i = 0; $i < 20; $i++) {
                    if ($i > 0) {
                        self::wait(0.05);
                    }

                    $yieldedAt[] = microtime(true) - $sourceStarted;
                    $lastYieldedAt = microtime(true) - $started;

                    yield new ServerEvent((string) $i);
                }
            } finally {
                $this->log[] = 'source finally';
            }
        };

        $flushes = $this->emit(EventStream::response($source(), $this->connection(), heartbeat: 10.0, maxDuration: 0.18));

        $elapsed = microtime(true) - $started;
        self::assertLessThan(0.5, $elapsed);
        self::assertSame(['source finally', 'emitter returned'], $this->log);
        self::assertNotSame([], $flushes);
        self::assertCount(\count($flushes) + 1, $yieldedAt, 'the stream stops at the first event it does not write');
        self::assertSame(
            array_map(static fn (int $i): string => "data: {$i}\n\n", array_keys($flushes)),
            $flushes,
        );

        foreach (array_keys($flushes) as $i) {
            self::assertLessThan(0.18, $yieldedAt[$i], "event {$i} was written, so it arrived before the deadline");
        }

        self::assertGreaterThanOrEqual(0.18, $lastYieldedAt, 'the unwritten event arrived at or after the deadline');
    }

    public function test_a_source_failure_propagates_after_its_events_and_cancels_the_heartbeat(): void
    {
        $before = EventLoop::getIdentifiers();
        $source = (function (): Generator {
            yield new ServerEvent('a');
            self::wait(0.01);

            throw new RuntimeException('source failed');
        })();
        $flushes = [];

        try {
            $this->emit(EventStream::response($source, $this->connection(), heartbeat: 1.0), $flushes);
            self::fail('The source failure was expected to propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('source failed', $failure->getMessage());
        }

        self::assertSame(["data: a\n\n"], $flushes);
        self::assertSame($before, EventLoop::getIdentifiers());
    }

    public function test_a_heartbeat_and_a_max_duration_must_be_positive(): void
    {
        foreach ([[0.0, null], [-1.0, null], [1.0, 0.0]] as [$heartbeat, $maxDuration]) {
            try {
                EventStream::response([], $this->connection(), $heartbeat, $maxDuration);
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException $refusal) {
                self::assertStringContainsString('must be positive', $refusal->getMessage());
            }
        }
    }

    /**
     * Yields $count events "0", "1", …,
     * waiting $wait seconds through a Revolt suspension before each one
     * after the first, and logging each step.
     *
     * @return Generator<int, ServerEvent>
     */
    private function source(int $count, float $wait = 0.0): Generator
    {
        try {
            for ($i = 0; $i < $count; $i++) {
                if ($i > 0 && $wait > 0.0) {
                    self::wait($wait);
                    $this->log[] = 'waited';
                }

                $this->log[] = "yield {$i}";

                yield new ServerEvent((string) $i);
            }
        } finally {
            $this->log[] = 'source finally';
        }
    }

    private static function wait(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        $callbackId = EventLoop::delay($seconds, static fn () => $suspension->resume());

        try {
            $suspension->suspend();
        } finally {
            EventLoop::cancel($callbackId);
        }
    }

    /**
     * Gone once $goneAfterWrites flushes have happened; never when null.
     */
    private function connection(?int $goneAfterWrites = null): ClientConnectionInterface
    {
        $flushes = &$this->flushCount;

        return new class ($goneAfterWrites, $flushes) implements ClientConnectionInterface {
            public function __construct(private readonly ?int $goneAfterWrites, private int &$flushes) {}

            #[\Override]
            public function isGone(): bool
            {
                return $this->goneAfterWrites !== null && $this->flushes >= $this->goneAfterWrites;
            }
        };
    }

    /**
     * Runs the emitter inside an output buffer and returns what each
     * flush carried. Bytes written but never flushed fail the test.
     *
     * @param list<string> $flushes
     * @return list<string>
     */
    private function emit(StreamedResponse $response, array &$flushes = []): array
    {
        $flushes = [];
        $unflushed = '';
        $this->flushCount = 0;
        $count = &$this->flushCount;

        ob_start(static function (string $buffer, int $phase) use (&$flushes, &$unflushed, &$count): string {
            if (($phase & PHP_OUTPUT_HANDLER_FLUSH) !== 0) {
                $flushes[] = $buffer;
                $count++;
            } else {
                $unflushed .= $buffer;
            }

            return '';
        });

        try {
            ($response->getEmitter())();
            $this->log[] = 'emitter returned';
        } finally {
            ob_end_clean();
            self::assertSame('', $unflushed, 'Output was written without a flush.');
        }

        return $flushes;
    }
}
