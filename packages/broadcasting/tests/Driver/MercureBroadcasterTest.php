<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Tests\Driver;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcastChannelRegistry;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\Driver\MercureBroadcaster;
use Kinetis\Broadcasting\Exception\InvalidPusherProtocolValueException;
use Kinetis\Broadcasting\Tests\Fixtures\FakeCurrentUser;
use Kinetis\Broadcasting\Tests\Fixtures\OrderChannelAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\TeamPresenceAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\TrackedChannelAuthorizer;
use Kinetis\Config\Config;
use Kinetis\Config\Exception\MissingConfigException;
use Kinetis\Container\AppScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\RevoltHttpClient\Exception\HttpRequestException;
use Kinetis\RevoltHttpClient\Http;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MercureBroadcasterTest extends TestCase
{
    private const string SECRET = 'mercure-secret-0123456789abcdef0123456789';

    private const string HUB_URL = 'http://mercure.internal:3000/.well-known/mercure';

    private const string PUBLIC_URL = 'https://app.test/.well-known/mercure';

    private const string ISSUER = 'https://app.test';

    private const string DETAIL_TYPE = 'https://mercure.rocks/authorization-detail';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $sent = [];

    public function test_broadcast_posts_a_private_update_with_a_publisher_token_for_its_topic(): void
    {
        $this->broadcaster()->broadcast('private-orders.42', 'OrderShipped', ['id' => 42]);

        self::assertCount(1, $this->sent);
        self::assertSame('POST', $this->sent[0]['method']);
        self::assertSame(self::HUB_URL, $this->sent[0]['url']);
        self::assertContains('Content-Type: application/x-www-form-urlencoded', $this->sent[0]['options']['headers']);

        parse_str($this->body(), $fields);
        self::assertSame(
            [
                'topic' => 'private-orders.42',
                'data' => '{"channels":["private-orders.42"],"event":"OrderShipped","payload":{"id":42}}',
                'private' => 'on',
            ],
            $fields,
        );

        [$header, $claims] = $this->decode($this->bearer());
        self::assertSame(['typ' => 'at+jwt', 'alg' => 'HS256'], $header);
        self::assertSame(self::ISSUER, $claims['iss']);
        self::assertSame(self::HUB_URL, $claims['aud']);
        self::assertEqualsWithDelta(time() + 60, $claims['exp'], 2);
        self::assertSame(
            [['type' => self::DETAIL_TYPE, 'actions' => ['publish'], 'topics' => [['match' => 'private-orders.42']]]],
            $claims['authorization_details'],
        );
    }

    public function test_a_presence_channel_is_published_private(): void
    {
        $this->broadcaster()->broadcast('presence-team.7', 'Moved', []);

        parse_str($this->body(), $fields);
        self::assertSame('on', $fields['private'] ?? null);
    }

    public function test_a_public_channel_is_published_without_the_private_flag(): void
    {
        $this->broadcaster()->broadcast('lobby', 'Opened', []);

        parse_str($this->body(), $fields);
        self::assertArrayNotHasKey('private', $fields);
        self::assertSame('lobby', $fields['topic']);
    }

    public function test_a_rejected_publish_throws(): void
    {
        $this->expectException(HttpRequestException::class);

        $this->broadcaster(new MockResponse('', ['http_code' => 403]))->broadcast('lobby', 'Opened', []);
    }

    public function test_a_channel_outside_the_grammar_is_refused_before_anything_is_sent(): void
    {
        try {
            $this->broadcaster()->broadcast('private-orders/42', 'OrderShipped', []);
            self::fail('Expected the channel name to be refused.');
        } catch (InvalidPusherProtocolValueException) {
            self::assertSame([], $this->sent);
        }
    }

    public function test_auth_answers_each_channel_and_grants_only_the_allowed_ones(): void
    {
        $response = $this->authorize(['channel_names' => [
            'private-orders.42',
            'presence-team.3',
            'private-invoices.1',
            'lobby',
        ]], '7');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [
                'channel_names' => [
                    ['name' => 'private-orders.42'],
                    ['name' => 'presence-team.3'],
                    ['name' => 'private-invoices.1', 'denied' => true],
                    ['name' => 'lobby'],
                ],
                'expires_in' => 300,
            ],
            json_decode((string) $response->getBody(), true),
        );

        [$header, $claims] = $this->decode($this->cookieToken($response));
        self::assertSame(['typ' => 'at+jwt', 'alg' => 'HS256'], $header);
        self::assertSame(self::ISSUER, $claims['iss']);
        self::assertSame(self::PUBLIC_URL, $claims['aud']);
        self::assertEqualsWithDelta(time() + 300, $claims['exp'], 2);
        self::assertSame(
            [
                ['type' => self::DETAIL_TYPE, 'actions' => ['subscribe'], 'topics' => [['match' => 'private-orders.42']]],
                [
                    'type' => self::DETAIL_TYPE,
                    'actions' => ['subscribe'],
                    'topics' => [
                        ['match' => 'presence-team.3'],
                        [
                            'match' => '/.well-known/mercure/subscriptions/:match_type/presence-team.3{/:subscriber}?',
                            'match_type' => 'urlpattern',
                        ],
                    ],
                    'payload' => ['user_id' => '7'],
                ],
            ],
            $claims['authorization_details'],
        );
    }

    public function test_a_refused_private_channel_is_denied_and_absent_from_the_grants(): void
    {
        $response = $this->authorize(['channel_names' => ['private-orders.42', 'presence-team.3']], '8');

        $answers = json_decode((string) $response->getBody(), true)['channel_names'];
        self::assertSame([['name' => 'private-orders.42', 'denied' => true], ['name' => 'presence-team.3']], $answers);

        $topics = array_merge(...array_map(
            static fn (array $detail): array => array_column($detail['topics'], 'match'),
            $this->decode($this->cookieToken($response))[1]['authorization_details'],
        ));
        self::assertNotContains('private-orders.42', $topics);
        self::assertContains('presence-team.3', $topics);
    }

    public function test_the_subscription_pattern_url_encodes_the_presence_topic(): void
    {
        $response = $this->authorize(['channel_names' => ['presence-team.a=b']], '7');

        $detail = $this->decode($this->cookieToken($response))[1]['authorization_details'][0];
        self::assertSame(
            '/.well-known/mercure/subscriptions/:match_type/presence-team.a%3Db{/:subscriber}?',
            $detail['topics'][1]['match'],
        );
    }

    /**
     * Echo drops every channel of a batch answered 4xx, so a channel
     * whose authorizer needs a login the request lacks is denied alone.
     */
    public function test_an_anonymous_request_is_denied_per_channel_rather_than_answered_401(): void
    {
        $response = $this->authorize(['channel_names' => ['private-orders.42', 'private-lobby']], null);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['name' => 'private-orders.42', 'denied' => true], ['name' => 'private-lobby']],
            json_decode((string) $response->getBody(), true)['channel_names'],
        );
    }

    public function test_a_response_without_grants_still_replaces_the_cookie(): void
    {
        $response = $this->authorize(['channel_names' => ['lobby', 'private-invoices.1']], '7');

        [, $claims] = $this->decode($this->cookieToken($response));
        self::assertArrayNotHasKey('authorization_details', $claims);
        self::assertSame(self::PUBLIC_URL, $claims['aud']);
    }

    public function test_the_cookie_is_host_only_secure_http_only_lax_and_expires_with_the_token(): void
    {
        $response = $this->authorize(['channel_names' => ['lobby']], '7');

        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression(
            '/^__Secure-mercure_access_token=[\w-]+\.[\w-]+\.[\w-]+; Path=\/; Max-Age=300; Secure; HttpOnly; SameSite=Lax$/',
            $cookie,
        );
        self::assertStringNotContainsStringIgnoringCase('Domain', $cookie);
    }

    public function test_a_name_outside_the_grammar_is_denied_without_running_its_authorizer(): void
    {
        $tracker = new TrackedChannelAuthorizer();
        $response = $this->authorize(['channel_names' => ['private-tracked.1/2', 'private-tracked.1']], null, $tracker);

        self::assertSame(
            [['name' => 'private-tracked.1/2', 'denied' => true], ['name' => 'private-tracked.1']],
            json_decode((string) $response->getBody(), true)['channel_names'],
        );
        self::assertSame(1, $tracker->calls);
    }

    public function test_a_repeated_name_is_answered_and_authorized_once(): void
    {
        $tracker = new TrackedChannelAuthorizer();
        $response = $this->authorize(['channel_names' => ['private-tracked.1', 'private-tracked.1']], null, $tracker);

        self::assertSame([['name' => 'private-tracked.1']], json_decode((string) $response->getBody(), true)['channel_names']);
        self::assertSame(1, $tracker->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedBodies(): iterable
    {
        yield 'not JSON' => ['channel_names=private-orders.42'];
        yield 'no channel_names' => ['{"channels":["private-orders.42"]}'];
        yield 'channel_names not a list' => ['{"channel_names":{"a":"private-orders.42"}}'];
        yield 'a non-string name' => ['{"channel_names":["private-orders.42",7]}'];
        yield 'an empty name' => ['{"channel_names":[""]}'];
        yield 'more than 100 names' => [json_encode(['channel_names' => array_map(
            static fn (int $i): string => "lobby.{$i}",
            range(0, 100),
        )], JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('malformedBodies')]
    public function test_a_malformed_body_is_422_and_sets_no_cookie(string $body): void
    {
        $response = $this->broadcaster()->authorizeChannels(
            new ServerRequest('POST', '/broadcasting/auth', [], $body),
            $this->authorizer('7'),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function test_one_hundred_names_are_accepted(): void
    {
        $response = $this->authorize(['channel_names' => array_map(static fn (int $i): string => "lobby.{$i}", range(1, 100))], '7');

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_from_config_defaults_the_public_url_cookie_name_and_ttl(): void
    {
        $broadcaster = MercureBroadcaster::fromConfig(new Config([
            'BROADCAST_MERCURE_URL' => self::HUB_URL,
            'BROADCAST_MERCURE_JWT_SECRET' => self::SECRET,
            'BROADCAST_MERCURE_JWT_ISSUER' => self::ISSUER,
        ]), $this->http());

        $response = $broadcaster->authorizeChannels(
            new ServerRequest('POST', '/broadcasting/auth', [], '{"channel_names":["lobby"]}'),
            $this->authorizer('7'),
        );

        self::assertStringStartsWith('__Secure-mercure_access_token=', $response->getHeaderLine('Set-Cookie'));
        self::assertStringContainsString('Max-Age=300;', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(self::HUB_URL, $this->decode($this->cookieToken($response))[1]['aud']);
    }

    public function test_from_config_reads_the_public_url_cookie_name_and_ttl(): void
    {
        $broadcaster = MercureBroadcaster::fromConfig(new Config([
            'BROADCAST_MERCURE_URL' => self::HUB_URL,
            'BROADCAST_MERCURE_PUBLIC_URL' => self::PUBLIC_URL,
            'BROADCAST_MERCURE_JWT_SECRET' => self::SECRET,
            'BROADCAST_MERCURE_JWT_ISSUER' => self::ISSUER,
            'BROADCAST_MERCURE_COOKIE_NAME' => 'mercureAuthorization',
            'BROADCAST_MERCURE_TOKEN_TTL' => '90',
        ]), $this->http());

        $response = $broadcaster->authorizeChannels(
            new ServerRequest('POST', '/broadcasting/auth', [], '{"channel_names":["lobby"]}'),
            $this->authorizer('7'),
        );

        self::assertStringStartsWith('mercureAuthorization=', $response->getHeaderLine('Set-Cookie'));
        self::assertStringContainsString('Max-Age=90;', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(90, json_decode((string) $response->getBody(), true)['expires_in']);
        self::assertSame(self::PUBLIC_URL, $this->decode($this->cookieToken($response))[1]['aud']);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidConfig(): iterable
    {
        yield 'short secret' => [['BROADCAST_MERCURE_JWT_SECRET' => str_repeat('s', 31)], 'BROADCAST_MERCURE_JWT_SECRET'];
        yield 'cookie name with a separator' => [['BROADCAST_MERCURE_COOKIE_NAME' => 'a;b'], 'BROADCAST_MERCURE_COOKIE_NAME'];
        yield 'zero ttl' => [['BROADCAST_MERCURE_TOKEN_TTL' => '0'], 'BROADCAST_MERCURE_TOKEN_TTL'];
        yield 'zero timeout' => [['BROADCAST_TIMEOUT' => '0'], 'BROADCAST_TIMEOUT'];
        yield 'relative hub url' => [['BROADCAST_MERCURE_URL' => '/.well-known/mercure'], 'absolute http(s) URL'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('invalidConfig')]
    public function test_from_config_refuses_invalid_values(array $override, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        MercureBroadcaster::fromConfig(new Config([
            'BROADCAST_MERCURE_URL' => self::HUB_URL,
            'BROADCAST_MERCURE_JWT_SECRET' => self::SECRET,
            'BROADCAST_MERCURE_JWT_ISSUER' => self::ISSUER,
            ...$override,
        ]), $this->http());
    }

    public function test_from_config_requires_an_issuer(): void
    {
        $this->expectException(MissingConfigException::class);

        MercureBroadcaster::fromConfig(new Config([
            'BROADCAST_MERCURE_URL' => self::HUB_URL,
            'BROADCAST_MERCURE_JWT_SECRET' => self::SECRET,
        ]), $this->http());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function authorize(array $body, ?string $userId, ?TrackedChannelAuthorizer $tracker = null): ResponseInterface
    {
        return $this->broadcaster()->authorizeChannels(
            new ServerRequest('POST', '/broadcasting/auth', ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)),
            $this->authorizer($userId, $tracker),
        );
    }

    private function authorizer(?string $userId, ?TrackedChannelAuthorizer $tracker = null): ChannelAuthorizer
    {
        $app = new AppScope();
        $registry = new BroadcastChannelRegistry();
        $registry->register(OrderChannelAuthorizer::class);
        $registry->register(TeamPresenceAuthorizer::class);
        $registry->register(TrackedChannelAuthorizer::class);
        $app->instance(BroadcastChannelRegistry::class, $registry);
        $app->instance(TrackedChannelAuthorizer::class, $tracker ?? new TrackedChannelAuthorizer());
        $app->boot();
        $scope = $app->createRequestScope();

        if ($userId !== null) {
            $scope->instance(CurrentUserInterface::class, new FakeCurrentUser($userId));
        }

        return new ChannelAuthorizer($scope, $registry);
    }

    private function broadcaster(?MockResponse $response = null): MercureBroadcaster
    {
        return new MercureBroadcaster($this->http($response), self::HUB_URL, self::PUBLIC_URL, self::SECRET, self::ISSUER);
    }

    private function http(?MockResponse $response = null): Http
    {
        return new Http(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->sent[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return $response ?? new MockResponse('urn:uuid:1');
        }));
    }

    private function body(): string
    {
        $body = $this->sent[0]['options']['body'] ?? null;
        self::assertIsString($body);

        return $body;
    }

    private function bearer(): string
    {
        foreach ($this->sent[0]['options']['headers'] as $line) {
            if (str_starts_with($line, 'Authorization: Bearer ')) {
                return substr($line, strlen('Authorization: Bearer '));
            }
        }

        self::fail('No bearer token was sent.');
    }

    private function cookieToken(ResponseInterface $response): string
    {
        self::assertSame(1, preg_match('/^[^=]+=([^;]+);/', $response->getHeaderLine('Set-Cookie'), $matches));

        return $matches[1];
    }

    /**
     * The signature is verified with the shared secret, so a claim this
     * reads is one the hub would accept as signed.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function decode(string $token): array
    {
        $claims = json_decode(json_encode(JWT::decode($token, new Key(self::SECRET, 'HS256')), JSON_THROW_ON_ERROR), true);
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true);

        return [$header, $claims];
    }
}
