<?php

declare(strict_types=1);

namespace Kinetis\Session\Middleware;

use Kinetis\Config\Config;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Session\Exception\SessionException;
use Kinetis\Session\Session;
use Kinetis\Session\SessionUserProviderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route middleware, declared after SessionMiddleware. When the session
 * is signed in ({@see Session::signIn()}) and the provider still knows
 * the user, registers that user on the request scope as
 * CurrentUserInterface, as {@see \Kinetis\Auth\BearerAuthMiddleware}
 * does for a bearer token. Otherwise answers 401 with no
 * `WWW-Authenticate`, since a cookie session has no challenge scheme.
 *
 * A sign-in older than SESSION_AUTH_LIFETIME seconds, or one whose user
 * the provider no longer finds, is removed before the 401. The removal
 * persists because the 401 is a returned response, which
 * SessionMiddleware commits; a thrown exception would not be.
 *
 * Not final, for the same reason SessionMiddleware and CsrfMiddleware
 * are not: joining a middleware group takes an otherwise-empty
 * `final readonly` subclass carrying `#[AsMiddlewareGroup]`.
 */
readonly class SessionAuthMiddleware implements MiddlewareInterface
{
    private int $lifetime;

    /**
     * @throws SessionException when SESSION_AUTH_LIFETIME is not positive
     */
    public function __construct(
        private RequestScope $scope,
        private SessionUserProviderInterface $users,
        Config $config,
    ) {
        $lifetime = $config->int('SESSION_AUTH_LIFETIME', 43200);

        if ($lifetime <= 0) {
            throw new SessionException("SESSION_AUTH_LIFETIME must be a positive number of seconds, got {$lifetime}.");
        }

        $this->lifetime = $lifetime;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // isRegistered(), not has(): Session is autowirable, so has() is
        // true whether or not SessionMiddleware ran.
        if (!$this->scope->isRegistered(Session::class)) {
            return ErrorResponse::create(500, 'SessionAuthMiddleware needs SessionMiddleware declared before it on this route.');
        }

        /** @var Session $session */
        $session = $this->scope->get(Session::class);
        $userId = $session->userId();
        $at = $session->authenticatedAt();

        if ($userId === null || $at === null) {
            return self::unauthorized();
        }

        $user = \time() - $at > $this->lifetime ? null : $this->users->findById($userId);

        if ($user === null) {
            $session->remove('_auth');

            return self::unauthorized();
        }

        $this->scope->instance(CurrentUserInterface::class, $user);

        return $handler->handle($request);
    }

    private static function unauthorized(): ResponseInterface
    {
        return JsonResponse::create(['error' => 'Unauthenticated.'], 401);
    }
}
