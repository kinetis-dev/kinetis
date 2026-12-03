<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Http;

use Kinetis\Broadcasting\BroadcasterInterface;
use Kinetis\Broadcasting\BroadcastChannelRegistry;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\ChannelAuthProtocolInterface;
use Kinetis\Broadcasting\Driver\CentrifugoBroadcaster;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Kinetis\Http\Responses\ErrorResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The endpoints a subscriber's client library calls before it may
 * receive a `private-*` or `presence-*` channel — discovered as ordinary
 * routes by installing `kinetis/broadcasting` (`extra.kinetis.scan`
 * names this class's own `Http` segment), never hand-registered.
 *
 * Takes the bound {@see BroadcasterInterface} —
 * {@see \Kinetis\Broadcasting\PackageBootstrap} binds that one id for
 * whichever driver `BROADCAST_DRIVER` names, so both routes resolve
 * under every driver, `"null"` included. Each driver's client protocol
 * differs, so `auth()` hands the request to the driver's
 * {@see ChannelAuthProtocolInterface} together with a
 * {@see ChannelAuthorizer} built over this request, and answers `404`
 * for a driver without one; `connectionToken()` exists for Centrifugo
 * alone.
 *
 * The controller is resolved through the request's own
 * {@see RequestScope} (constructor-injected directly, the same
 * self-injection `BearerAuthMiddleware`/`EventDispatcher` already rely
 * on), so a `CurrentUserInterface` an upstream auth middleware
 * registered on this request is visible here.
 *
 * That middleware joins the `broadcasting` group with
 * `#[AsMiddlewareGroup('broadcasting')]`, keeping authentication on
 * these routes. {@see BroadcastOriginMiddleware} is the group's permanent
 * member, so the reference resolves wherever this package is installed —
 * including for an application whose authorizers are all anonymous,
 * which needs no member of its own.
 */
#[Middleware('@broadcasting')]
final readonly class BroadcastAuthController
{
    public function __construct(
        private RequestScope $scope,
        private BroadcastChannelRegistry $channels,
        private BroadcasterInterface $broadcaster,
    ) {}

    /**
     * @return ResponseInterface|array<string, mixed>
     */
    #[Post('/broadcasting/auth')]
    public function auth(ServerRequestInterface $request): ResponseInterface|array
    {
        if (!$this->broadcaster instanceof ChannelAuthProtocolInterface) {
            return self::notOffered();
        }

        return $this->broadcaster->authorizeChannels($request, new ChannelAuthorizer($this->scope, $this->channels));
    }

    /**
     * The Centrifugo connection token, whose `sub` is the request's user
     * id or `""` when anonymous. Discovered under every driver, and
     * `404` for any but Centrifugo.
     *
     * @return ResponseInterface|array{token: string}
     */
    #[Post('/broadcasting/connection-token')]
    public function connectionToken(): ResponseInterface|array
    {
        if (!$this->broadcaster instanceof CentrifugoBroadcaster) {
            return self::notOffered();
        }

        return ['token' => $this->broadcaster->connectionToken(new ChannelAuthorizer($this->scope, $this->channels)->userId())];
    }

    private static function notOffered(): ResponseInterface
    {
        return ErrorResponse::create(404, 'The configured broadcast driver does not offer this endpoint.');
    }
}
