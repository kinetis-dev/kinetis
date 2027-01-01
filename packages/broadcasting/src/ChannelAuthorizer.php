<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting;

use InvalidArgumentException;
use Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;

/**
 * Runs the application's `#[BroadcastChannel]` authorizer for one
 * `private-*` or `presence-*` channel and reports the outcome as a value,
 * leaving the wire answer to the bound driver's
 * {@see ChannelAuthProtocolInterface}. Built per request by
 * `BroadcastAuthController` over that request's own {@see RequestScope},
 * and called on the dispatching Fiber, which an authorizer that touches
 * the ORM or a transaction requires.
 *
 * @internal
 */
final readonly class ChannelAuthorizer
{
    private const string PRIVATE_PREFIX = 'private-';

    private const string PRESENCE_PREFIX = 'presence-';

    public function __construct(
        private RequestScope $scope,
        private BroadcastChannelRegistry $channels,
    ) {}

    /** Whether $channelName needs authorization: a `private-*` or `presence-*` name. */
    public static function isGuarded(string $channelName): bool
    {
        return str_starts_with($channelName, self::PRIVATE_PREFIX) || self::isPresence($channelName);
    }

    public static function isPresence(string $channelName): bool
    {
        return str_starts_with($channelName, self::PRESENCE_PREFIX);
    }

    /**
     * The request's `CurrentUserInterface` id as a string, or `""` when
     * the request carries no identity.
     */
    public function userId(): string
    {
        if (!$this->scope->isRegistered(CurrentUserInterface::class)) {
            return '';
        }

        /** @var CurrentUserInterface $user */
        $user = $this->scope->get(CurrentUserInterface::class);

        return (string) $user->id();
    }

    /**
     * Strips the prefix, matches the bare name against the registry,
     * resolves the request's `CurrentUserInterface` when the authorizer
     * declares it, and calls the authorizer.
     *
     * A presence channel is allowed only by presence data that passes
     * {@see PusherProtocol::assertValidPresenceData()}, so every driver
     * receives a string `user_id`; that array is returned as is. Any
     * other result of a presence authorizer, and anything but `true`
     * from a private one, is {@see ChannelAuthorization::Denied}.
     *
     * @return ChannelAuthorization|array<array-key, mixed>
     * @throws InvalidArgumentException when $channelName is not guarded;
     *     callers answer public channels themselves
     */
    public function authorize(string $channelName): ChannelAuthorization|array
    {
        if (!self::isGuarded($channelName)) {
            throw new InvalidArgumentException('Only private-* and presence-* channels are authorized.');
        }

        $isPresence = self::isPresence($channelName);
        $match = $this->channels->match(
            substr($channelName, strlen($isPresence ? self::PRESENCE_PREFIX : self::PRIVATE_PREFIX)),
        );

        if ($match === null) {
            return ChannelAuthorization::NoAuthorizer;
        }

        $arguments = array_values($match->params);

        if ($match->usesCurrentUser) {
            if (!$this->scope->isRegistered(CurrentUserInterface::class)) {
                return ChannelAuthorization::AuthenticationRequired;
            }

            array_unshift($arguments, $this->scope->get(CurrentUserInterface::class));
        }

        /** @var object $authorizer */
        $authorizer = $this->scope->get($match->class);
        // The registry found the method on its class at discovery.
        $result = $authorizer->{$match->method}(...$arguments); // @phpstan-ignore method.dynamicName

        if (!$isPresence) {
            return $result === true ? ChannelAuthorization::Allowed : ChannelAuthorization::Denied;
        }

        if (!is_array($result)) {
            return ChannelAuthorization::Denied;
        }

        // A malformed presence result (a missing or non-string user_id,
        // list-shaped data, an oversized or unencodable payload) is the
        // authorizer's own bug, answered as a refusal and never granted.
        try {
            PusherProtocol::assertValidPresenceData($result);
        } catch (InvalidPusherProtocolValueException) {
            return ChannelAuthorization::Denied;
        }

        return $result;
    }
}
