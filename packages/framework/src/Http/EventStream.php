<?php

declare(strict_types=1);

namespace Kinetis\Http;

use InvalidArgumentException;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\ResponseWriter;
use Nyholm\Psr7\Response;
use Revolt\EventLoop;
use Throwable;

/**
 * A Server-Sent Events response: {@see response()} returns a
 * StreamedResponse whose emitter writes each {@see ServerEvent} of a
 * source as one write to the runtime's {@see ResponseWriter}, so it
 * takes the same Kernel, scope and adapter path as any other streamed
 * response.
 *
 * {@link https://kinetis.dev/docs/routing-validation.html#server-sent-events}
 * states the heartbeat, termination and source-ownership contract.
 */
final class EventStream
{
    private const string HEARTBEAT = ": ping\n\n";

    /** Set by the heartbeat once the client is gone or its write failed. */
    private bool $stopped = false;

    private ?Throwable $heartbeatFailure = null;

    /**
     * @param iterable<ServerEvent>|null $events null once the emitter has taken it
     */
    private function __construct(
        private ?iterable $events,
        private readonly ClientConnectionInterface $connection,
        private readonly float $heartbeat,
        private readonly ?float $maxDuration,
    ) {}

    /**
     * @param iterable<ServerEvent> $events consumed when the response is emitted
     * @param float $heartbeat seconds between `: ping` comment frames while the source waits
     * @param float|null $maxDuration seconds after which the stream ends; null for no bound
     */
    public static function response(
        iterable $events,
        ClientConnectionInterface $connection,
        float $heartbeat = 15.0,
        ?float $maxDuration = null,
    ): StreamedResponse {
        if (!($heartbeat > 0.0)) {
            throw new InvalidArgumentException("An event stream's heartbeat must be positive, got {$heartbeat}.");
        }

        if ($maxDuration !== null && !($maxDuration > 0.0)) {
            throw new InvalidArgumentException("An event stream's maxDuration must be positive, got {$maxDuration}.");
        }

        $stream = new self($events, $connection, $heartbeat, $maxDuration);

        return new StreamedResponse(new Response(200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]), $stream->emit(...));
    }

    /**
     * $events is the last reference to the source once the property is
     * cleared, so a generator stopped at a yield is destroyed, running
     * its `finally` blocks, when this returns, before the lease around
     * the emitter releases the request scope.
     */
    private function emit(ResponseWriter $writer): void
    {
        $events = $this->events ?? [];
        $this->events = null;
        $deadline = $this->maxDuration === null ? null : \hrtime(true) + (int) ($this->maxDuration * 1e9);

        // Unreferenced: it only runs while the source waits on a watcher
        // of its own, and must not keep the loop alive by itself.
        $heartbeat = EventLoop::unreference(EventLoop::repeat(
            $this->heartbeat,
            fn (string $callbackId) => $this->beat($writer, $callbackId),
        ));

        try {
            foreach ($events as $event) {
                if ($this->stopped || ($deadline !== null && \hrtime(true) >= $deadline)) {
                    break;
                }

                // One write per frame: the writer delivers each write
                // whole and in order, so a heartbeat never splits it.
                $writer->write($event->encode());
            }
        } finally {
            EventLoop::cancel($heartbeat);
        }

        if ($this->heartbeatFailure !== null) {
            throw $this->heartbeatFailure;
        }
    }

    /**
     * Runs on the event loop while the emitter is suspended, so it writes
     * between whole frames. It cannot end the source's wait: it records
     * why the stream must stop, and the emitter stops at the source's
     * next event. Never throws, since a throw from a loop callback would
     * surface inside the source's wait.
     */
    private function beat(ResponseWriter $writer, string $callbackId): void
    {
        try {
            $writer->write(self::HEARTBEAT);
            $gone = $this->connection->isGone();
        } catch (Throwable $failure) {
            $this->heartbeatFailure = $failure;
            $gone = true;
        }

        if ($gone) {
            $this->stopped = true;
            EventLoop::cancel($callbackId);
        }
    }
}
