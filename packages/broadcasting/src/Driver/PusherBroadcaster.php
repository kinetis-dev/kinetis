<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Driver;

use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcasterInterface;
use Kinetis\Broadcasting\ChannelAuthorization;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\ChannelAuthProtocolInterface;
use Kinetis\Broadcasting\PusherProtocol;
use Kinetis\Config\Config;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\RevoltHttpClient\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Speaks the Pusher Channels REST/auth protocol — the wire format Soketi,
 * Laravel Reverb, and Pusher's own hosted service all implement
 * identically, so this one driver covers all three; only the host/port/
 * TLS configuration differs between them. Built on `kinetis/revolt-http-client`'s
 * {@see Http}, so `broadcast()` suspends the calling Fiber rather than
 * blocking the worker while the WebSocket server accepts the event.
 *
 * The signing algorithm here is verified against `pusher/pusher-php-server`'s
 * own `build_auth_query_params()`/`authorizeChannel()` implementation,
 * not reconstructed from documentation: every parameter (`auth_key`,
 * `auth_timestamp`, `auth_version`, and, for a trigger request,
 * `body_md5`) is lexically sorted before being joined into
 * `"{method}\n{path}\n{key}={value}&..."` — unescaped, no URL-encoding —
 * and HMAC-SHA256'd (hex output) with the app secret. Channel
 * authorization signs `"{socketId}:{channelName}"` (private) or
 * `"{socketId}:{channelName}:{channelDataJson}"` (presence) the same way.
 */
final readonly class PusherBroadcaster implements BroadcasterInterface, ChannelAuthProtocolInterface
{
    private const string NOT_AUTHORIZED = 'Not authorized.';

    public function __construct(
        private Http $http,
        private string $appId,
        private string $key,
        #[\SensitiveParameter]
        private string $secret,
        private string $host = 'api.pusherapp.com',
        private int $port = 443,
        private bool $useTls = true,
    ) {}

    /**
     * The trigger deadline belongs to this factory, not to $http: the
     * configured `BROADCAST_TIMEOUT` is applied over whatever budget an
     * injected client already carried, so every trigger built here runs
     * under the deadline the configuration names. Construct this class
     * directly to keep a caller's own `Http` exactly as it is.
     *
     * @throws InvalidArgumentException when `BROADCAST_PORT` is outside
     *     the TCP range or `BROADCAST_TIMEOUT` is not above zero
     */
    public static function fromConfig(Config $config, Http $http, string $connection = 'default'): self
    {
        $portKey = Config::scopedKey('BROADCAST_PORT', $connection);
        $port = $config->int($portKey, 443);

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException("{$portKey} must be a valid TCP port (1-65535), got {$port}.");
        }

        $timeoutKey = Config::scopedKey('BROADCAST_TIMEOUT', $connection);
        $timeout = $config->float($timeoutKey, Http::DEFAULT_TIMEOUT_SECONDS);

        if ($timeout <= 0.0) {
            throw new InvalidArgumentException("{$timeoutKey} must be a number of seconds above zero, got {$timeout}.");
        }

        return new self(
            $http->withTimeout($timeout),
            $config->required(Config::scopedKey('BROADCAST_APP_ID', $connection)),
            $config->required(Config::scopedKey('BROADCAST_KEY', $connection)),
            $config->required(Config::scopedKey('BROADCAST_SECRET', $connection)),
            $config->string(Config::scopedKey('BROADCAST_HOST', $connection), 'api.pusherapp.com'),
            $port,
            $config->bool(Config::scopedKey('BROADCAST_TLS', $connection), true),
        );
    }

    /**
     * Returns once the broker answered 2xx: the trigger was accepted for
     * fan-out, never proof that a subscriber received the event.
     *
     * One wire attempt, not repeated here. A `Timeout` or `Transport`
     * failure leaves the outcome unknown — the broker may have accepted
     * the trigger before its answer was lost — so a caller that sends
     * the event again can fan it out twice.
     *
     * @param array<string, mixed> $payload
     * @throws \Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException
     *     when $channel doesn't match the Pusher protocol's own
     *     grammar — raised before anything is encoded or sent.
     * @throws \Kinetis\RevoltHttpClient\Exception\HttpRequestException
     *     when an attempted request does not produce a 2xx response;
     *     {@link https://kinetis.dev/docs/revolt-http-client.html}'s
     *     "When a request fails" is the authority for what each
     *     `category` means.
     * @throws \JsonException when $payload cannot be JSON-encoded.
     */
    #[\Override]
    public function broadcast(string $channel, string $event, array $payload): void
    {
        // A broker can answer 2xx for channel names the protocol's own
        // grammar rejects — a healthy-looking publish to a channel no
        // conforming subscription could ever be authorized for. The
        // trigger boundary is held to the same rule the signing
        // methods enforce.
        PusherProtocol::assertValidChannelName($channel);

        // The wire format encodes `data` as a JSON string nested inside
        // the outer JSON body, not a raw nested object — confirmed
        // against the real SDK's make_event(), which always
        // json_encode()s the payload separately before it ever reaches
        // the outer json_encode() call.
        $body = json_encode(
            ['name' => $event, 'channels' => [$channel], 'data' => json_encode($payload, JSON_THROW_ON_ERROR)],
            JSON_THROW_ON_ERROR,
        );

        $path = "/apps/{$this->appId}/events";

        // md5() here is the Pusher REST API's own body_md5 parameter — a
        // body-integrity checksum every trigger request carries, not a
        // security control; the actual request authentication is the
        // HMAC-SHA256 signature sign() computes below. Every Pusher-
        // protocol server (Soketi, Reverb, Pusher's own) expects exactly
        // this, so there's no algorithm to swap.
        $bodyMd5 = md5($body); // NOSONAR

        $this->http
            ->send('POST', $this->baseUrl() . $this->signedQuery('POST', $path, ['body_md5' => $bodyMd5]), [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'],
            ])
            ->throw();
    }

    /**
     * The request pusher-js and Laravel Echo send for one channel: form
     * fields `socket_id` and `channel_name`, answered with the signed
     * `auth` (and, for a presence channel, `channel_data`), `401` when
     * the authorizer needs an identity the request lacks, `403` when no
     * authorizer matches or it refuses, and `422` for a missing or
     * malformed field or a public channel.
     *
     * @return ResponseInterface|array<string, mixed>
     */
    #[\Override]
    public function authorizeChannels(ServerRequestInterface $request, ChannelAuthorizer $authorizer): ResponseInterface|array
    {
        // RequestBodyMiddleware is the one place a body becomes fields:
        // it bounds the bytes and, for the form media types alone,
        // publishes them as getParsedBody(). Anything it did not parse —
        // no body at all, form-looking bytes under an unrelated content
        // type — reaches here with nothing to read and meets the
        // required-fields 422 below.
        $parsed = $request->getParsedBody();
        $data = is_array($parsed) ? $parsed : [];

        $socketId = $data['socket_id'] ?? null;
        $channelName = $data['channel_name'] ?? null;

        if (!is_string($socketId) || !is_string($channelName) || $socketId === '' || $channelName === '') {
            return ErrorResponse::create(422, 'socket_id and channel_name are required.');
        }

        // Checked before anything else touches $socketId/$channelName —
        // including which authorizer (if any) is registered for the
        // channel — so a malformed request never causes an application
        // authorizer to run at all, not merely never causes its result
        // to be trusted.
        if (!PusherProtocol::isValidSocketId($socketId) || !PusherProtocol::isValidChannelName($channelName)) {
            return ErrorResponse::create(422, 'socket_id or channel_name does not match the Pusher protocol grammar.');
        }

        if (!ChannelAuthorizer::isGuarded($channelName)) {
            return ErrorResponse::create(422, 'Only private-* and presence-* channels are authorized here.');
        }

        $result = $authorizer->authorize($channelName);

        if (is_array($result)) {
            return $this->authorizePresenceChannel($socketId, $channelName, $result);
        }

        return match ($result) {
            ChannelAuthorization::Allowed => ['auth' => $this->authorizeChannel($socketId, $channelName)],
            ChannelAuthorization::AuthenticationRequired => ErrorResponse::create(401, 'Authentication is required to subscribe to this channel.'),
            ChannelAuthorization::NoAuthorizer => ErrorResponse::create(403, "No authorizer is registered for channel \"{$channelName}\"."),
            ChannelAuthorization::Denied => ErrorResponse::create(403, self::NOT_AUTHORIZED),
        };
    }

    /**
     * The `auth` field a private-channel subscription response carries.
     *
     * @throws \Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException
     *     when $socketId or $channelName doesn't match the Pusher
     *     protocol's own grammar — checked here too, not only by
     *     `authorizeChannels()`, so a direct call to this method
     *     can never sign a value no conforming Pusher/Soketi/Reverb
     *     endpoint could ever accept.
     */
    public function authorizeChannel(string $socketId, string $channelName): string
    {
        PusherProtocol::assertValidSocketId($socketId);
        PusherProtocol::assertValidChannelName($channelName);

        return $this->key . ':' . $this->sign("{$socketId}:{$channelName}");
    }

    /**
     * The presence-channel subscription response, signed over the
     * socket id, channel name, and $channelData's own canonical
     * encoding — {@see PusherProtocol::assertValidPresenceData()}
     * computes that encoding and is what's actually signed over, so the
     * returned `channel_data` is always the exact bytes the signature
     * covers, never a caller's own separately re-encoded copy that
     * could drift from it.
     *
     * @param array<array-key, mixed> $channelData
     * @return array{auth: string, channel_data: string}
     * @throws \Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException
     *     when $socketId or $channelName doesn't match the Pusher
     *     protocol's own grammar, or $channelData isn't a valid presence
     *     identity — see `authorizeChannel()`'s own docblock for why
     *     this is checked here too, not only by `authorizeChannels()`.
     */
    public function authorizePresenceChannel(string $socketId, string $channelName, array $channelData): array
    {
        PusherProtocol::assertValidSocketId($socketId);
        PusherProtocol::assertValidChannelName($channelName);
        $channelDataJson = PusherProtocol::assertValidPresenceData($channelData);

        return [
            'auth' => $this->key . ':' . $this->sign("{$socketId}:{$channelName}:{$channelDataJson}"),
            'channel_data' => $channelDataJson,
        ];
    }

    private function sign(string $stringToSign): string
    {
        return hash_hmac('sha256', $stringToSign, $this->secret);
    }

    private function baseUrl(): string
    {
        $scheme = $this->useTls ? 'https' : 'http';

        return "{$scheme}://{$this->host}:{$this->port}";
    }

    /**
     * @param array<string, string> $extraParams query params beyond the
     *     three every request signs — `body_md5` for a trigger request,
     *     none for anything else this driver builds
     */
    private function signedQuery(string $method, string $path, array $extraParams): string
    {
        $params = [
            'auth_key' => $this->key,
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
            ...$extraParams,
        ];
        ksort($params);

        $stringToSign = $method . "\n" . $path . "\n" . $this->joinParams($params);
        $params['auth_signature'] = $this->sign($stringToSign);
        ksort($params);

        return $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, string> $params
     */
    private function joinParams(array $params): string
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            $pairs[] = "{$key}={$value}";
        }

        return implode('&', $pairs);
    }
}
