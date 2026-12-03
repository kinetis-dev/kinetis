<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Driver;

use Firebase\JWT\JWT;
use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcasterInterface;
use Kinetis\Broadcasting\ChannelAuthorization;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\ChannelAuthProtocolInterface;
use Kinetis\Broadcasting\PusherProtocol;
use Kinetis\Config\Config;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\RevoltHttpClient\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Publishes to a Mercure hub — standalone `dunglas/mercure` or the one
 * FrankenPHP embeds — and answers Laravel Echo's Mercure connector on
 * `POST /broadcasting/auth`.
 *
 * Every token is an RFC 9068 access token (`typ: at+jwt`) signed HS256
 * with one secret, carrying `iss`, `aud`, `exp` and the hub's
 * `authorization_details`. The publisher token's audience is the hub URL
 * this driver posts to; the subscriber token's is the public URL the
 * browser opens, because the hub expects the resource identifier of the
 * URL each request reached.
 *
 * Application-scoped and request-neutral: it holds configuration only,
 * and every token, cookie and request is built per call.
 */
final readonly class MercureBroadcaster implements BroadcasterInterface, ChannelAuthProtocolInterface
{
    public const string DEFAULT_COOKIE_NAME = '__Secure-mercure_access_token';

    public const int DEFAULT_TOKEN_TTL = 300;

    /** Echo's own limit per connection, and the hub's per token. */
    public const int MAX_CHANNEL_NAMES = 100;

    private const string DETAIL_TYPE = 'https://mercure.rocks/authorization-detail';

    /** A publisher token covers one request. */
    private const int PUBLISHER_TOKEN_TTL = 60;

    /** RFC 6265's cookie-name grammar: the name goes into Set-Cookie verbatim. */
    private const string COOKIE_NAME_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    /** HS256 needs a key of at least 256 bits; firebase/php-jwt refuses shorter ones. */
    private const int MIN_SECRET_BYTES = 32;

    private Http $hub;

    private string $publishPath;

    private string $subscriptionsPath;

    /**
     * @param Http $http bound here to $hubUrl's origin, so the publisher
     *     token reaches the hub and nothing else
     * @param string $hubUrl where updates are posted, and the publisher
     *     token's audience
     * @param string $publicUrl the hub URL browsers open, and the
     *     subscriber token's audience; its path prefixes the presence
     *     subscription topics
     */
    public function __construct(
        Http $http,
        private string $hubUrl,
        private string $publicUrl,
        #[\SensitiveParameter]
        private string $secret,
        private string $issuer,
        private string $cookieName = self::DEFAULT_COOKIE_NAME,
        private int $tokenTtl = self::DEFAULT_TOKEN_TTL,
    ) {
        [$origin, $this->publishPath] = self::split($hubUrl);
        $this->hub = $http->withBaseUrl($origin);
        $this->subscriptionsPath = rtrim(self::split($publicUrl)[1], '/') . '/subscriptions';
    }

    /**
     * The publish deadline is `BROADCAST_TIMEOUT`, applied over whatever
     * budget $http carried.
     *
     * @throws InvalidArgumentException when a URL is not absolute
     *     http(s), the secret is shorter than 32 bytes, the cookie name
     *     is not an RFC 6265 token, or the TTL or timeout is not above
     *     zero
     * @throws \Kinetis\Config\Exception\MissingConfigException
     */
    public static function fromConfig(Config $config, Http $http, string $connection = 'default'): self
    {
        $url = $config->required(Config::scopedKey('BROADCAST_MERCURE_URL', $connection));

        $secretKey = Config::scopedKey('BROADCAST_MERCURE_JWT_SECRET', $connection);
        $secret = $config->required($secretKey);

        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException("{$secretKey} must be at least 32 bytes, the minimum HS256 key length.");
        }

        $cookieKey = Config::scopedKey('BROADCAST_MERCURE_COOKIE_NAME', $connection);
        $cookieName = $config->string($cookieKey, self::DEFAULT_COOKIE_NAME);

        if (preg_match(self::COOKIE_NAME_PATTERN, $cookieName) !== 1) {
            throw new InvalidArgumentException("{$cookieKey} must be an RFC 6265 cookie name.");
        }

        $ttlKey = Config::scopedKey('BROADCAST_MERCURE_TOKEN_TTL', $connection);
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
            $url,
            $config->string(Config::scopedKey('BROADCAST_MERCURE_PUBLIC_URL', $connection), $url),
            $secret,
            $config->required(Config::scopedKey('BROADCAST_MERCURE_JWT_ISSUER', $connection)),
            $cookieName,
            $ttl,
        );
    }

    /**
     * Posts one update whose topic is $channel and whose data is the
     * envelope `{"channels": [$channel], "event": ..., "payload": ...}`
     * Echo's Mercure connector dispatches. A `private-*` or `presence-*`
     * channel is published `private`, so only a subscriber granted its
     * topic receives it.
     *
     * Returns once the hub answered 2xx: the update was accepted for
     * fan-out, never proof that a subscriber received it. One wire
     * attempt, not repeated here. A `Timeout` or `Transport` failure
     * leaves the outcome unknown — the hub may have accepted the update
     * before its answer was lost — so sending the event again can
     * deliver it twice.
     *
     * @param array<string, mixed> $payload
     * @throws \Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException
     *     when $channel is outside the channel-name grammar, before
     *     anything is sent
     * @throws \Kinetis\RevoltHttpClient\Exception\HttpRequestException
     *     when the request does not produce a 2xx response
     * @throws \JsonException when $payload cannot be JSON-encoded
     */
    #[\Override]
    public function broadcast(string $channel, string $event, array $payload): void
    {
        PusherProtocol::assertValidChannelName($channel);

        $fields = [
            'topic' => $channel,
            'data' => json_encode(['channels' => [$channel], 'event' => $event, 'payload' => $payload], JSON_THROW_ON_ERROR),
        ];

        if (ChannelAuthorizer::isGuarded($channel)) {
            $fields['private'] = 'on';
        }

        $token = $this->token($this->hubUrl, [self::detail('publish', [['match' => $channel]])], self::PUBLISHER_TOKEN_TTL);

        $this->hub
            ->send('POST', $this->publishPath, [
                'body' => http_build_query($fields),
                'headers' => [
                    'Authorization' => "Bearer {$token}",
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
            ])
            ->throw();
    }

    /**
     * Echo's request: a JSON body `{"channel_names": [...]}` naming every
     * channel the page wants, at most {@see MAX_CHANNEL_NAMES}. Each
     * guarded name is authorized on its own and answered in
     * `channel_names` as `{"name": ...}`, with `"denied": true` when
     * refused; a public name is answered without a grant. The response
     * always sets the subscriber cookie, which replaces the previous one
     * and grants exactly the allowed channels of this request — Echo
     * sends every channel it holds on each call.
     *
     * Only a body that is not that shape is a `422`: Echo drops every
     * channel of a batch answered 4xx.
     */
    #[\Override]
    public function authorizeChannels(ServerRequestInterface $request, ChannelAuthorizer $authorizer): ResponseInterface
    {
        $names = self::channelNames((string) $request->getBody());

        if ($names === null) {
            return ErrorResponse::create(
                422,
                'The body must be a JSON object whose channel_names is a list of at most '
                    . self::MAX_CHANNEL_NAMES . ' non-empty channel names.',
            );
        }

        $answers = [];
        $details = [];

        foreach ($names as $name) {
            if (!ChannelAuthorizer::isGuarded($name)) {
                $answers[] = ['name' => $name];

                continue;
            }

            // A name outside the channel grammar never reaches an
            // authorizer; refusing it alone keeps the rest of the batch.
            $result = PusherProtocol::isValidChannelName($name)
                ? $authorizer->authorize($name)
                : ChannelAuthorization::Denied;

            if (is_array($result)) {
                $details[] = $this->presenceDetail($name, $result);
            } elseif ($result === ChannelAuthorization::Allowed) {
                $details[] = self::detail('subscribe', [['match' => $name]]);
            } else {
                $answers[] = ['name' => $name, 'denied' => true];

                continue;
            }

            $answers[] = ['name' => $name];
        }

        return JsonResponse::create(['channel_names' => $answers, 'expires_in' => $this->tokenTtl])
            ->withAddedHeader('Set-Cookie', $this->cookie($this->token($this->publicUrl, $details, $this->tokenTtl)));
    }

    /**
     * @return list<string>|null the distinct names, or null when the
     *     body is not the expected shape
     */
    private static function channelNames(string $body): ?array
    {
        $decoded = json_decode($body, true, 4);
        $names = is_array($decoded) ? ($decoded['channel_names'] ?? null) : null;

        if (!is_array($names) || !array_is_list($names) || count($names) > self::MAX_CHANNEL_NAMES) {
            return null;
        }

        foreach ($names as $name) {
            if (!is_string($name) || $name === '') {
                return null;
            }
        }

        /** @var list<string> $names */
        return array_values(array_unique($names));
    }

    /**
     * The channel's topic, and the hub's subscription topics for it —
     * one per subscriber, which is how join and leave events and the
     * member list reach this subscriber — carrying this member's
     * presence data as the payload the hub publishes for its own
     * subscription.
     *
     * @param array<array-key, mixed> $presence
     * @return array<string, mixed>
     */
    private function presenceDetail(string $channel, array $presence): array
    {
        $detail = self::detail('subscribe', [
            ['match' => $channel],
            [
                'match' => $this->subscriptionsPath . '/:match_type/' . rawurlencode($channel) . '{/:subscriber}?',
                'match_type' => 'urlpattern',
            ],
        ]);
        $detail['payload'] = $presence;

        return $detail;
    }

    /**
     * @param list<array<string, string>> $topics
     * @return array<string, mixed>
     */
    private static function detail(string $action, array $topics): array
    {
        return ['type' => self::DETAIL_TYPE, 'actions' => [$action], 'topics' => $topics];
    }

    /**
     * @param list<array<string, mixed>> $details
     */
    private function token(string $audience, array $details, int $ttl): string
    {
        $claims = ['iss' => $this->issuer, 'aud' => $audience, 'exp' => time() + $ttl];

        if ($details !== []) {
            $claims['authorization_details'] = $details;
        }

        return JWT::encode($claims, $this->secret, 'HS256', null, ['typ' => 'at+jwt']);
    }

    /**
     * Host-only (no Domain), so the hub must be served from the
     * application's own host for the browser to send it.
     */
    private function cookie(string $token): string
    {
        return "{$this->cookieName}={$token}; Path=/; Max-Age={$this->tokenTtl}; Secure; HttpOnly; SameSite=Lax";
    }

    /**
     * @return array{0: string, 1: string} the origin, and the path
     */
    private static function split(string $url): array
    {
        $parts = parse_url($url);

        if (
            $parts === false
            || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
        ) {
            throw new InvalidArgumentException('A Mercure hub URL must be an absolute http(s) URL with no query, fragment or credentials.');
        }

        $origin = "{$parts['scheme']}://{$parts['host']}" . (isset($parts['port']) ? ":{$parts['port']}" : '');

        return [$origin, $parts['path'] ?? '/'];
    }
}
