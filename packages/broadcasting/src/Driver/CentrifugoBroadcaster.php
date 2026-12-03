<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Driver;

use Firebase\JWT\JWT;
use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcasterInterface;
use Kinetis\Broadcasting\ChannelAuthorization;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\ChannelAuthProtocolInterface;
use Kinetis\Broadcasting\Exception\BroadcastingException;
use Kinetis\Broadcasting\PusherProtocol;
use Kinetis\Config\Config;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\RevoltHttpClient\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Publishes through a Centrifugo v6 server API and issues the HS256
 * connection and subscription tokens centrifuge-js asks for.
 *
 * Applications keep Kinetis channel names; this driver maps
 * `private-x` to Centrifugo's `$private:x` and `presence-x` to
 * `$presence:x`, so each lands in its namespace, and leaves a public
 * name as it is. A name outside the channel-name grammar, or carrying
 * `#`, is refused: Centrifugo reserves `:`, `#`, `$`, `/`, `*` and `&`,
 * and the grammar already excludes the others.
 *
 * Application-scoped and request-neutral: it holds configuration only,
 * and every token and request is built per call.
 */
final readonly class CentrifugoBroadcaster implements BroadcasterInterface, ChannelAuthProtocolInterface
{
    public const int DEFAULT_TOKEN_TTL = 300;

    private const string PRIVATE_NAMESPACE = '$private:';

    private const string PRESENCE_NAMESPACE = '$presence:';

    /** HS256 needs a key of at least 256 bits; firebase/php-jwt refuses shorter ones. */
    private const int MIN_SECRET_BYTES = 32;

    private Http $api;

    /**
     * @param Http $http bound here to $url, so the API key reaches the
     *     server API and nothing else
     * @param string $url the server API base URL, e.g. `http://centrifugo:8000`
     */
    public function __construct(
        Http $http,
        string $url,
        #[\SensitiveParameter]
        string $apiKey,
        #[\SensitiveParameter]
        private string $tokenSecret,
        private int $tokenTtl = self::DEFAULT_TOKEN_TTL,
    ) {
        $this->api = $http->withBaseUrl($url)->withHeaders(['X-API-Key' => $apiKey]);
    }

    /**
     * The publish deadline is `BROADCAST_TIMEOUT`, applied over whatever
     * budget $http carried.
     *
     * @throws InvalidArgumentException when the token secret is shorter
     *     than 32 bytes, or the TTL or timeout is not above zero
     * @throws \Kinetis\Config\Exception\MissingConfigException
     * @throws \Kinetis\RevoltHttpClient\Exception\HttpRequestException
     *     when the URL is not an absolute http(s) base URL
     */
    public static function fromConfig(Config $config, Http $http, string $connection = 'default'): self
    {
        $secretKey = Config::scopedKey('BROADCAST_CENTRIFUGO_TOKEN_SECRET', $connection);
        $secret = $config->required($secretKey);

        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException("{$secretKey} must be at least 32 bytes, the minimum HS256 key length.");
        }

        $ttlKey = Config::scopedKey('BROADCAST_CENTRIFUGO_TOKEN_TTL', $connection);
        $ttl = $config->int($ttlKey, self::DEFAULT_TOKEN_TTL);

        if ($ttl <= 0) {
            throw new InvalidArgumentException("{$ttlKey} must be a number of seconds above zero, got {$ttl}.");
        }

        $timeoutKey = Config::scopedKey('BROADCAST_TIMEOUT', $connection);
        $timeout = $config->float($timeoutKey, Http::DEFAULT_TIMEOUT_SECONDS);

        if ($timeout <= 0.0) {
            throw new InvalidArgumentException("{$timeoutKey} must be a number of seconds above zero, got {$timeout}.");
        }

        return new self(
            $http->withTimeout($timeout),
            $config->required(Config::scopedKey('BROADCAST_CENTRIFUGO_URL', $connection)),
            $config->required(Config::scopedKey('BROADCAST_CENTRIFUGO_API_KEY', $connection)),
            $secret,
            $ttl,
        );
    }

    /**
     * Sends `POST /api/publish` with the mapped channel and the data
     * `{"event": ..., "payload": ...}`.
     *
     * Returns once Centrifugo answered 2xx without an `error` member:
     * the publication was accepted, never proof that a subscriber
     * received it. Centrifugo reports a refusal such as an unknown
     * namespace as a 200 whose body carries `error`, so the body is
     * read before success is reported. One wire attempt, not repeated
     * here; a `Timeout` or `Transport` failure leaves the outcome
     * unknown, and sending the event again can deliver it twice.
     *
     * @param array<string, mixed> $payload
     * @throws BroadcastingException when $channel is not a valid
     *     Centrifugo-mappable name, before anything is sent, or when
     *     Centrifugo answers with an `error`
     * @throws \Kinetis\RevoltHttpClient\Exception\HttpRequestException
     *     when the request does not produce a 2xx JSON response
     */
    #[\Override]
    public function broadcast(string $channel, string $event, array $payload): void
    {
        $body = $this->api
            ->send('POST', 'api/publish', [
                'json' => ['channel' => self::hubChannel($channel), 'data' => ['event' => $event, 'payload' => $payload]],
            ])
            ->throw()
            ->json();

        $error = $body['error'] ?? null;

        if ($error !== null) {
            throw BroadcastingException::centrifugoRefused(
                is_array($error) && is_int($error['code'] ?? null) ? $error['code'] : 0,
                is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '',
            );
        }
    }

    /**
     * centrifuge-js's `getToken` request for one channel: a JSON body
     * `{"channel": "$private:x"}` or `{"channel": "$presence:x"}`,
     * answered with `{"token": ...}` — a subscription token whose `sub`
     * is the request's user id (`""` when anonymous), whose `channel` is
     * that channel, and, for a presence channel, whose `info` is the
     * authorizer's presence data. `401` when the authorizer needs an
     * identity the request lacks, `403` when no authorizer matches or it
     * refuses, `422` for any other body.
     *
     * @return ResponseInterface|array{token: string}
     */
    #[\Override]
    public function authorizeChannels(ServerRequestInterface $request, ChannelAuthorizer $authorizer): ResponseInterface|array
    {
        $decoded = json_decode((string) $request->getBody(), true, 3);
        $hubChannel = is_array($decoded) ? ($decoded['channel'] ?? null) : null;
        $channel = is_string($hubChannel) ? self::kinetisChannel($hubChannel) : null;

        if ($channel === null) {
            return ErrorResponse::create(
                422,
                'The body must be a JSON object whose channel is a $private: or $presence: channel.',
            );
        }

        $result = $authorizer->authorize($channel);

        if (is_array($result)) {
            return ['token' => $this->subscriptionToken($authorizer->userId(), $hubChannel, $result)];
        }

        return match ($result) {
            ChannelAuthorization::Allowed => ['token' => $this->subscriptionToken($authorizer->userId(), $hubChannel)],
            ChannelAuthorization::AuthenticationRequired => ErrorResponse::create(401, 'Authentication is required to subscribe to this channel.'),
            ChannelAuthorization::NoAuthorizer, ChannelAuthorization::Denied => ErrorResponse::create(403, 'Not authorized.'),
        };
    }

    /**
     * The connection token centrifuge-js connects with: `sub` is
     * $userId, `""` for an anonymous connection.
     */
    public function connectionToken(string $userId): string
    {
        return $this->token(['sub' => $userId]);
    }

    /**
     * The Centrifugo channel a Kinetis channel name publishes to.
     *
     * @throws BroadcastingException
     */
    private static function hubChannel(string $channel): string
    {
        if (!self::isMappable($channel)) {
            throw BroadcastingException::invalidCentrifugoChannel();
        }

        return match (true) {
            ChannelAuthorizer::isPresence($channel) => self::PRESENCE_NAMESPACE . substr($channel, strlen('presence-')),
            ChannelAuthorizer::isGuarded($channel) => self::PRIVATE_NAMESPACE . substr($channel, strlen('private-')),
            default => $channel,
        };
    }

    /**
     * The guarded Kinetis name a `$private:`/`$presence:` channel maps
     * from, or null for anything else — a public channel needs no token.
     */
    private static function kinetisChannel(string $hubChannel): ?string
    {
        $channel = match (true) {
            str_starts_with($hubChannel, self::PRIVATE_NAMESPACE) => 'private-' . substr($hubChannel, strlen(self::PRIVATE_NAMESPACE)),
            str_starts_with($hubChannel, self::PRESENCE_NAMESPACE) => 'presence-' . substr($hubChannel, strlen(self::PRESENCE_NAMESPACE)),
            default => null,
        };

        return $channel !== null && self::isMappable($channel) ? $channel : null;
    }

    private static function isMappable(string $channel): bool
    {
        return PusherProtocol::isValidChannelName($channel) && !str_contains($channel, '#');
    }

    /**
     * @param array<array-key, mixed>|null $presence
     */
    private function subscriptionToken(string $userId, string $hubChannel, ?array $presence = null): string
    {
        $claims = ['sub' => $userId, 'channel' => $hubChannel];

        if ($presence !== null) {
            $claims['info'] = $presence;
        }

        return $this->token($claims);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function token(array $claims): string
    {
        return JWT::encode([...$claims, 'exp' => time() + $this->tokenTtl], $this->tokenSecret, 'HS256');
    }
}
