<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting;

/**
 * The outcome of {@see ChannelAuthorizer::authorize()} other than an
 * allowed presence channel, which is its presence data instead. Each
 * driver's {@see ChannelAuthProtocolInterface} turns it into that
 * protocol's own answer.
 *
 * @internal
 */
enum ChannelAuthorization
{
    /** No `#[BroadcastChannel]` pattern matches the channel name. */
    case NoAuthorizer;

    /** The authorizer takes `CurrentUserInterface` and the request carries none. */
    case AuthenticationRequired;

    /**
     * The authorizer refused, returned something other than its
     * protocol's grant, or returned presence data without a valid
     * `user_id`.
     */
    case Denied;

    /** A private channel's authorizer returned `true`. */
    case Allowed;
}
