<?php

declare(strict_types=1);

namespace Kinetis\Http;

use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Logging\SafeLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Revolt\EventLoop;
use Throwable;

/**
 * The single owner of one streamed response's RequestScope, and the
 * identity of that ownership: the wrapper {@see Kernel} hands back holds
 * this object, and every `with*` clone of that wrapper holds the same
 * one.
 *
 * Released exactly once, by whichever settlement reaches it first: the
 * wrapper's emitter finishing, the wrapper being abandoned, or the last
 * reference to it being dropped without either.
 *
 * release() contains and logs a disposal failure instead of raising it:
 * every path that reaches it has already settled what the client gets:
 * an emitted stream's status, headers and part of its body are on the
 * wire, and an abandoned or dropped one's replacement is the adapter's
 * or a middleware's own response, so there is nothing left to turn into
 * the generic 500 a buffered response's disposal failure legitimately
 * becomes ({@see Kernel::disposeScope()}). A failure raised by the
 * emitter itself stays primary.
 *
 * $collectCycles is Kernel's own `collectsCyclesAfterRequest`: a
 * collection cycle follows a released stream scope for the same reason
 * it follows an ordinary disposal, and it belongs here because the
 * settlements that reach this lease through the response never pass
 * through Kernel at all.
 *
 * The destructor covers a wrapper nothing settled: a middleware that
 * answered with a response of its own, a caller that read the status and
 * dropped it, an adapter that refused the stream without abandoning it.
 * It logs a warning and disposes the scope on the next loop turn rather
 * than inline, because disposal can suspend (a dispose callback issuing
 * an asynchronous ROLLBACK) and a destructor run by the cycle collector
 * cannot switch Fibers. Once the last wrapper is gone nothing can emit
 * the body any more, so no emitter is still writing against the scope
 * that is released. The destructor is not the isolation guarantee: a fatal bailout
 * skips it, and an exception trace or a retaining logger can hold the
 * last reference long after the request. An owner that knows the body
 * will never be written says so through
 * {@see \Kinetis\Runtime\StreamableResponseInterface::abandon()}.
 *
 * @internal
 */
final class StreamScopeLease
{
    private bool $released = false;

    public function __construct(
        private readonly AppScope $app,
        private readonly RequestScope $scope,
        public readonly string $method,
        public readonly string $path,
        private readonly bool $collectCycles = false,
    ) {}

    /**
     * Disposes the scope on the first call and does nothing on every
     * later one. Never throws, so every caller (including a `finally`
     * around a failing emitter) can run it unconditionally.
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;

        self::dispose($this->app, $this->scope, $this->method, $this->path, $this->collectCycles);
    }

    public function __destruct()
    {
        if ($this->released) {
            return;
        }

        $this->released = true;

        // The closure captures what the release needs and not $this,
        // which is being destroyed.
        $app = $this->app;
        $scope = $this->scope;
        $method = $this->method;
        $path = $this->path;
        $collectCycles = $this->collectCycles;

        EventLoop::queue(static function () use ($app, $scope, $method, $path, $collectCycles): void {
            SafeLogger::logFrom(
                static function () use ($app): LoggerInterface {
                    /** @var LoggerInterface */
                    return $app->get(LoggerInterface::class);
                },
                LogLevel::WARNING,
                'Streamed response for {method} {path} was neither emitted nor abandoned; releasing its request scope.',
                [
                    'method' => $method,
                    'path' => $path,
                ],
            );

            self::dispose($app, $scope, $method, $path, $collectCycles);
        });
    }

    private static function dispose(AppScope $app, RequestScope $scope, string $method, string $path, bool $collectCycles): void
    {
        try {
            $scope->dispose();
        } catch (Throwable $disposeFailure) {
            // logFrom(), not log(): resolving LoggerInterface is part of
            // what must not escape here, since this scope is already
            // disposed and a throwing binding on AppScope would leave
            // the emitter's own `finally` raising a cleanup failure over
            // a stream that is already partly delivered.
            SafeLogger::logFrom(
                static function () use ($app): LoggerInterface {
                    /** @var LoggerInterface */
                    return $app->get(LoggerInterface::class);
                },
                LogLevel::ERROR,
                'Request scope disposal failed after streaming {method} {path}: {message}',
                [
                    'method' => $method,
                    'path' => $path,
                    'message' => $disposeFailure->getMessage(),
                    'exception' => $disposeFailure,
                ],
            );
        } finally {
            if ($collectCycles) {
                gc_collect_cycles();
            }
        }
    }
}
