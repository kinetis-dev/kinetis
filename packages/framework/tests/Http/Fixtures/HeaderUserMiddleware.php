<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Registers the request's `X-User` header as its current user on the
 * request's own scope.
 */
final readonly class HeaderUserMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RequestScope $scope,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->scope->instance(CurrentUserInterface::class, new FakeCurrentUser($request->getHeaderLine('X-User')));

        return $handler->handle($request);
    }
}
