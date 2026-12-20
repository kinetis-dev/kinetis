<?php

declare(strict_types=1);

namespace Kinetis\Http;

use Closure;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Runtime\ClientConnectionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Kernel's global middleware pipeline for one request, terminating at
 * Kernel's dispatch core with that request's own client connection.
 *
 * The middleware list and the core are the Kernel's, fixed for its
 * lifetime; the connection is the only per-request value, and it lives
 * in this object and the clones it hands inward, never on the Kernel.
 * A middleware may call the handler it receives more than once, or from
 * another Fiber, like {@see MiddlewarePipeline}'s, and every call reaches
 * the core with the same connection.
 *
 * @internal Kernel's own pipeline; compose application pipelines with
 *           {@see MiddlewarePipeline}.
 */
final readonly class GlobalPipeline implements RequestHandlerInterface
{
    /**
     * @param list<MiddlewareInterface> $middleware
     * @param Closure(ServerRequestInterface, ClientConnectionInterface): ResponseInterface $core
     */
    public function __construct(
        private array $middleware,
        private Closure $core,
        private ClientConnectionInterface $connection,
        private Telemetry $telemetry,
        private int $position = 0,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $next = $this->middleware[$this->position] ?? null;

        if ($next === null) {
            return ($this->core)($request, $this->connection);
        }

        $inner = clone($this, ['position' => $this->position + 1]);

        if (!$this->telemetry->enabled()) {
            return $next->process($request, $inner);
        }

        $token = $this->telemetry->middlewareEntered($next::class);

        try {
            $response = $next->process($request, $inner);
            $this->telemetry->middlewareExited($token, null);

            return $response;
        } catch (Throwable $e) {
            $this->telemetry->middlewareExited($token, $e);

            throw $e;
        }
    }
}
