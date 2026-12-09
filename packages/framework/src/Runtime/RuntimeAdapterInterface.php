<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Bridges an external PHP execution environment to the runtime-agnostic
 * Kernel. Implementations own everything environment-specific: how a
 * request arrives (superglobals, an event payload, a runtime-API poll) and
 * how a response leaves (echo + headers, a return payload, ...). The
 * Kernel itself never sees any of that; it only ever consumes and returns
 * PSR-7.
 */
interface RuntimeAdapterInterface
{
    /**
     * The one message a client sees for a request body that could not be
     * parsed: fixed, and silent about the input, which may be
     * attacker-controlled. An adapter hands its body on raw and
     * `Kinetis\Http\Middleware\RequestBodyMiddleware` answers a parse
     * failure with a 400 carrying this message, so the answer is the
     * same under every runtime; the runtime conformance suite
     * (`Kinetis\Testing\Runtime`) holds each adapter to it. The constant
     * lives here because this interface is the contract the suite drives
     * every adapter through.
     */
    public const string MALFORMED_BODY_MESSAGE = 'The request body could not be parsed.';

    /**
     * The message of the `501` an adapter that cannot emit a
     * {@see StreamableResponseInterface} answers with, after abandoning
     * the stream. A real HTTP response rather than a transport-level
     * error, so a client sees a clean refusal; a conformance driver
     * recognizes the refusal by this exact status and message pairing,
     * since nothing else on the wire tells it from a handler that
     * genuinely answered `501`.
     */
    public const string STREAMING_NOT_SUPPORTED_MESSAGE = 'This runtime cannot emit a streaming response.';

    /**
     * Start the execution loop (persistent runtimes) or process the single
     * pending request/event (boot-and-die runtimes), invoking $handler once
     * per request with the PSR-7 request that arrived and emitting whatever
     * PSR-7 response it returns back to the environment.
     *
     * The second argument tells whether that request's client has left.
     * {@see \Kinetis\Http\Kernel} binds it into the request's
     * RequestScope. A runtime that cannot observe a departure passes
     * {@see UnobservableClientConnection}.
     *
     * Once a request is answered, the event loop must run what that
     * request left queued before the process ends or blocks for the next
     * one, without waiting for the loop to become empty: a streamed
     * response nothing settled releases its RequestScope from a queued
     * callback. A runtime whose loop runs continuously does this already.
     *
     * @param callable(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $handler
     */
    public function run(callable $handler): void;

    /**
     * Whether a full `gc_collect_cycles()` follows every request-scope
     * disposal, including the deferred disposal a streamed response
     * carries on its {@see \Kinetis\Http\StreamScopeLease}. True for a
     * worker that keeps AppScope warm and serves one request at a time,
     * where cycles would otherwise accumulate between requests; false
     * under a boot-and-die SAPI, whose request shutdown frees them, and
     * for a runtime serving concurrent requests, where a full collection
     * would pause every request in flight. {@see HttpStartup}
     * reads it once and hands it to {@see \Kinetis\Http\Kernel}, the
     * only consumer.
     */
    public function collectsCyclesAfterRequest(): bool;
}
