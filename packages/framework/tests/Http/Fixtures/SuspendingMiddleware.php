<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Fiber;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Suspends the current Fiber before calling inward when the request
 * carries `X-Suspend`, so a test can run another request on the same
 * Kernel in between, and echoes `X-Request-Id` onto the response.
 */
final class SuspendingMiddleware implements MiddlewareInterface
{
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->hasHeader('X-Suspend')) {
            Fiber::suspend();
        }

        return $handler->handle($request)->withHeader('X-Request-Id', $request->getHeaderLine('X-Request-Id'));
    }
}
