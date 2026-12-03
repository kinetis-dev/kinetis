<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A driver's client-facing channel-authorization protocol: how its
 * client library asks `POST /broadcasting/auth` for channels, and what
 * the answer carries. `BroadcastAuthController` answers `404` when the
 * bound driver does not implement it.
 *
 * Implementations read the request, call $authorizer for each guarded
 * channel on the calling Fiber, and keep nothing between calls: the
 * driver is application-scoped, and the request, identity and grants
 * belong to this one call.
 *
 * @internal
 */
interface ChannelAuthProtocolInterface
{
    /**
     * @return ResponseInterface|array<string, mixed>
     */
    public function authorizeChannels(ServerRequestInterface $request, ChannelAuthorizer $authorizer): ResponseInterface|array;
}
