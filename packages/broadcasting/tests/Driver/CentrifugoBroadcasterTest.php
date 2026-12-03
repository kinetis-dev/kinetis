<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Tests\Driver;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcastChannelRegistry;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\Driver\CentrifugoBroadcaster;
use Kinetis\Broadcasting\Exception\BroadcastingException;
use Kinetis\Broadcasting\Tests\Fixtures\FakeCurrentUser;
use Kinetis\Broadcasting\Tests\Fixtures\OrderChannelAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\TeamPresenceAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\TrackedChannelAuthorizer;
use Kinetis\Config\Config;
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

final class CentrifugoBroadcasterTest extends TestCase
{
    private const string SECRET = 'centrifugo-secret-0123456789abcdef01234';

    private const string API_KEY = 'api-key';

    private const string URL = 'http://centrifugo.internal:8000';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $sent = [];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function channelMappings(): iterable
    {
        yield 'private' => ['private-orders.42', '$private:orders.42'];
        yield 'presence' => ['presence-team.7', '$presence:team.7'];
        yield 'public' => ['orders', 'orders'];
    }

    #[DataProvider('channelMappings')]
    public function test_broadcast_publishes_the_mapped_channel_with_the_api_key(string $channel, string $hubChannel): void
    {
        $this->broadcaster()->broadcast($channel, 'OrderShipped', ['id' => 42]);

        self::assertCount(1, $this->sent);
        self::assertSame('POST', $this->sent[0]['method']);
        self::assertSame(self::URL . '/api/publish', $this->sent[0]['url']);
        self::assertContains('X-API-Key: ' . self::API_KEY, $this->sent[0]['options']['headers']);
        self::assertSame(
            ['channel' => $hubChannel, 'data' => ['event' => 'OrderShipped', 'payload' => ['id' => 42]]],
            json_decode($this->sent[0]['options']['body'], true),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedNames(): iterable
    {
        foreach ([':', '#', '$', '/', '*', '&'] as $character) {
            yield "public {$character}" => ["orders{$character}42"];
            yield "private {$character}" => ["private-orders{$character}42"];
        }

        yield 'leading #' => ['#orders'];
    }

    #[DataProvider('reservedNames')]
    public function test_a_reserved_character_is_refused_before_anything_is_sent(string $channel): void
    {
        try {
            $this->broadcaster()->broadcast($channel, 'OrderShipped', []);
            self::fail('Expected the channel name to be refused.');
        } catch (BroadcastingException) {
            self::assertSame([], $this->sent);
        }
    }

    public function test_a_200_carrying_an_error_throws(): void
    {
        $this->expectException(BroadcastingException::class);
        $this->expectExceptionMessage('error 102 "unknown channel"');

        $this->broadcaster(new MockResponse('{"error":{"code":102,"message":"unknown channel"}}'))
            ->broadcast('orders', 'OrderShipped', []);
    }

    public function test_a_rejected_api_key_throws(): void
    {
        $this->expectException(HttpRequestException::class);

        $this->broadcaster(new MockResponse('', ['http_code' => 401]))->broadcast('orders', 'OrderShipped', []);
    }

    public function test_a_private_channel_gets_a_subscription_token_for_the_user(): void
    {
        $result = $this->authorize('{"channel":"$private:orders.42"}', '7');

        self::assertIsArray($result);
        $claims = $this->decode($result['token']);
        self::assertSame('7', $claims['sub']);
        self::assertSame('$private:orders.42', $claims['channel']);
        self::assertEqualsWithDelta(time() + 300, $claims['exp'], 2);
        self::assertArrayNotHasKey('info', $claims);
    }

    public function test_a_presence_channel_token_carries_the_presence_data_as_info(): void
    {
        $result = $this->authorize('{"channel":"$presence:team.3"}', '7');

        self::assertIsArray($result);
        $claims = $this->decode($result['token']);
        self::assertSame('7', $claims['sub']);
        self::assertSame('$presence:team.3', $claims['channel']);
        self::assertSame(['user_id' => '7'], $claims['info']);
    }

    public function test_an_anonymous_allowed_subscription_has_an_empty_sub(): void
    {
        $result = $this->authorize('{"channel":"$private:lobby"}', null);

        self::assertIsArray($result);
        self::assertSame('', $this->decode($result['token'])['sub']);
    }

    public function test_a_refused_channel_is_403(): void
    {
        $result = $this->authorize('{"channel":"$private:orders.42"}', '8');

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(403, $result->getStatusCode());
    }

    public function test_an_unregistered_channel_is_403(): void
    {
        $result = $this->authorize('{"channel":"$private:invoices.1"}', '7');

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(403, $result->getStatusCode());
    }

    public function test_an_authorizer_needing_a_user_on_an_anonymous_request_is_401(): void
    {
        $result = $this->authorize('{"channel":"$private:orders.42"}', null);

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(401, $result->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unauthorizableBodies(): iterable
    {
        yield 'not JSON' => ['channel=$private:tracked.1'];
        yield 'no channel' => ['{"channel_name":"$private:tracked.1"}'];
        yield 'a public channel' => ['{"channel":"tracked.1"}'];
        yield 'a Kinetis name' => ['{"channel":"private-tracked.1"}'];
        yield 'another namespace' => ['{"channel":"$other:tracked.1"}'];
        yield 'a nested namespace separator' => ['{"channel":"$private:tracked:1"}'];
        yield 'a reserved character' => ['{"channel":"$private:tracked.1&2"}'];
    }

    #[DataProvider('unauthorizableBodies')]
    public function test_a_body_naming_no_guarded_channel_is_422_before_any_authorizer_runs(string $body): void
    {
        $tracker = new TrackedChannelAuthorizer();
        $result = $this->authorize($body, '7', $tracker);

        self::assertInstanceOf(ResponseInterface::class, $result);
        self::assertSame(422, $result->getStatusCode());
        self::assertSame(0, $tracker->calls);
    }

    public function test_the_connection_token_carries_the_user_id_or_an_empty_sub(): void
    {
        $broadcaster = $this->broadcaster();

        $user = $this->decode($broadcaster->connectionToken('7'));
        self::assertSame('7', $user['sub']);
        self::assertEqualsWithDelta(time() + 300, $user['exp'], 2);
        self::assertSame('', $this->decode($broadcaster->connectionToken(''))['sub']);
    }

    public function test_from_config_reads_the_ttl_and_binds_the_url_and_key(): void
    {
        $broadcaster = CentrifugoBroadcaster::fromConfig(new Config([
            'BROADCAST_CENTRIFUGO_URL' => self::URL,
            'BROADCAST_CENTRIFUGO_API_KEY' => self::API_KEY,
            'BROADCAST_CENTRIFUGO_TOKEN_SECRET' => self::SECRET,
            'BROADCAST_CENTRIFUGO_TOKEN_TTL' => '60',
        ]), $this->http());

        self::assertEqualsWithDelta(time() + 60, $this->decode($broadcaster->connectionToken('7'))['exp'], 2);

        $broadcaster->broadcast('orders', 'OrderShipped', []);
        self::assertSame(self::URL . '/api/publish', $this->sent[0]['url']);
        self::assertContains('X-API-Key: ' . self::API_KEY, $this->sent[0]['options']['headers']);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidConfig(): iterable
    {
        yield 'short secret' => [['BROADCAST_CENTRIFUGO_TOKEN_SECRET' => str_repeat('s', 31)], 'BROADCAST_CENTRIFUGO_TOKEN_SECRET'];
        yield 'zero ttl' => [['BROADCAST_CENTRIFUGO_TOKEN_TTL' => '0'], 'BROADCAST_CENTRIFUGO_TOKEN_TTL'];
        yield 'zero timeout' => [['BROADCAST_TIMEOUT' => '0'], 'BROADCAST_TIMEOUT'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('invalidConfig')]
    public function test_from_config_refuses_invalid_values(array $override, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        CentrifugoBroadcaster::fromConfig(new Config([
            'BROADCAST_CENTRIFUGO_URL' => self::URL,
            'BROADCAST_CENTRIFUGO_API_KEY' => self::API_KEY,
            'BROADCAST_CENTRIFUGO_TOKEN_SECRET' => self::SECRET,
            ...$override,
        ]), $this->http());
    }

    /**
     * @return ResponseInterface|array<string, mixed>
     */
    private function authorize(string $body, ?string $userId, ?TrackedChannelAuthorizer $tracker = null): ResponseInterface|array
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

        return $this->broadcaster()->authorizeChannels(
            new ServerRequest('POST', '/broadcasting/auth', ['Content-Type' => 'application/json'], $body),
            new ChannelAuthorizer($scope, $registry),
        );
    }

    private function broadcaster(?MockResponse $response = null): CentrifugoBroadcaster
    {
        return new CentrifugoBroadcaster($this->http($response), self::URL, self::API_KEY, self::SECRET);
    }

    private function http(?MockResponse $response = null): Http
    {
        return new Http(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->sent[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return $response ?? new MockResponse('{"result":{}}');
        }));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $token): array
    {
        return json_decode(json_encode(JWT::decode($token, new Key(self::SECRET, 'HS256')), JSON_THROW_ON_ERROR), true);
    }
}
