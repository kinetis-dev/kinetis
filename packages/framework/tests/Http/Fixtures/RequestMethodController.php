<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Http\RequestMethod;
use Kinetis\Http\Responses\BufferedResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * Answers with an `X-Request-Method` header naming what its request's
 * scope holds as the RequestMethod: the method and whether it is safe. A
 * header, because a HEAD response carries no body.
 */
final readonly class RequestMethodController
{
    public function __construct(
        private RequestScope $scope,
    ) {}

    #[MethodRoute('GET', '/request-method')]
    #[MethodRoute('HEAD', '/request-method')]
    #[MethodRoute('OPTIONS', '/request-method')]
    #[MethodRoute('QUERY', '/request-method')]
    #[MethodRoute('POST', '/request-method')]
    #[MethodRoute('PUT', '/request-method')]
    #[MethodRoute('PATCH', '/request-method')]
    #[MethodRoute('DELETE', '/request-method')]
    public function show(): ResponseInterface
    {
        if (!$this->scope->isRegistered(RequestMethod::class)) {
            return new BufferedResponse(200, ['X-Request-Method' => 'absent']);
        }

        /** @var RequestMethod $method */
        $method = $this->scope->get(RequestMethod::class);

        return new BufferedResponse(200, ['X-Request-Method' => $method->method . ' ' . ($method->isSafe() ? 'safe' : 'unsafe')]);
    }
}
