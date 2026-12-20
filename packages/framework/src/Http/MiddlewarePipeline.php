<?php

declare(strict_types=1);

namespace Kinetis\Http;

use Kinetis\Instrumentation\Telemetry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * The standard PSR-15 "onion": each middleware wraps the next handler in
 * the list, terminating at $core once the list is exhausted. Kernel uses
 * this for a matched route's own middleware, wrapping just
 * Dispatcher::dispatch(); its global pipeline is {@see GlobalPipeline},
 * which carries the request's client connection to its core.
 *
 * The handler a middleware receives is a clone of this pipeline
 * positioned one layer further in, sharing the same list. It is
 * immutable, so a middleware may call it more than once, or from
 * another Fiber, and each call runs every inner layer.
 */
final readonly class MiddlewarePipeline implements RequestHandlerInterface
{
    /** @var list<MiddlewareInterface> */
    private array $middleware;

    /** The index of the middleware this handler runs next. */
    private int $position;

    /**
     * @param list<MiddlewareInterface> $middleware
     */
    public function __construct(
        array $middleware,
        private RequestHandlerInterface $core,
    ) {
        $this->middleware = array_values($middleware);
        $this->position = 0;
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $next = $this->middleware[$this->position] ?? null;

        if ($next === null) {
            return $this->core->handle($request);
        }

        $inner = clone($this, ['position' => $this->position + 1]);
        $telemetry = Telemetry::global();

        if (!$telemetry->enabled()) {
            return $next->process($request, $inner);
        }

        $token = $telemetry->middlewareEntered($next::class);

        try {
            $response = $next->process($request, $inner);
            $telemetry->middlewareExited($token, null);

            return $response;
        } catch (Throwable $e) {
            $telemetry->middlewareExited($token, $e);

            throw $e;
        }
    }
}
