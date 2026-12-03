<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Tests\Http;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Kinetis\Broadcasting\BroadcasterInterface;
use Kinetis\Broadcasting\BroadcastChannelRegistry;
use Kinetis\Broadcasting\Driver\CentrifugoBroadcaster;
use Kinetis\Broadcasting\Driver\MercureBroadcaster;
use Kinetis\Broadcasting\Driver\PusherBroadcaster;
use Kinetis\Broadcasting\Http\BroadcastAuthController;
use Kinetis\Broadcasting\Http\BroadcastOriginMiddleware;
use Kinetis\Broadcasting\NullBroadcaster;
use Kinetis\Broadcasting\Tests\Fixtures\OrderChannelAuthorizer;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Kinetis\RevoltHttpClient\Http;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The JSON protocols through a real Kernel: RequestBodyMiddleware stages
 * the body without parsing it, and each driver reads the staged bytes
 * itself. The routes exist under every driver, and answer 404 where the
 * bound driver offers no such endpoint.
 */
final class BroadcastAuthJsonKernelTest extends TestCase
{
    private const string SECRET = 'kernel-secret-0123456789abcdef0123456789';

    public function test_mercure_reads_echos_json_batch_through_the_kernel(): void
    {
        $response = $this->kernel($this->mercure())->handle($this->json('/broadcasting/auth', '{"channel_names":["private-lobby","lobby"]}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['channel_names' => [['name' => 'private-lobby'], ['name' => 'lobby']], 'expires_in' => 300],
            json_decode((string) $response->getBody(), true),
        );
        self::assertStringStartsWith('__Secure-mercure_access_token=', $response->getHeaderLine('Set-Cookie'));
    }

    public function test_centrifugo_reads_get_tokens_json_body_through_the_kernel(): void
    {
        $response = $this->kernel($this->centrifugo())->handle($this->json('/broadcasting/auth', '{"channel":"$private:lobby"}'));

        self::assertSame(200, $response->getStatusCode());
        $token = json_decode((string) $response->getBody(), true)['token'];
        $claims = (array) JWT::decode($token, new Key(self::SECRET, 'HS256'));
        self::assertSame('$private:lobby', $claims['channel']);
        self::assertSame('', $claims['sub']);
    }

    public function test_centrifugo_issues_an_anonymous_connection_token(): void
    {
        $response = $this->kernel($this->centrifugo())->handle($this->json('/broadcasting/connection-token', ''));

        self::assertSame(200, $response->getStatusCode());
        $token = json_decode((string) $response->getBody(), true)['token'];
        self::assertSame('', ((array) JWT::decode($token, new Key(self::SECRET, 'HS256')))['sub']);
    }

    /**
     * @return iterable<string, array{string, BroadcasterInterface}>
     */
    public static function endpointsADriverDoesNotOffer(): iterable
    {
        $http = new Http(new MockHttpClient());

        yield 'connection token under pusher' => ['/broadcasting/connection-token', new PusherBroadcaster($http, '1', 'key', 'secret')];
        yield 'connection token under mercure' => [
            '/broadcasting/connection-token',
            new MercureBroadcaster($http, 'http://hub.test/.well-known/mercure', 'http://hub.test/.well-known/mercure', self::SECRET, 'https://app.test'),
        ];
        yield 'connection token under null' => ['/broadcasting/connection-token', new NullBroadcaster()];
        yield 'auth under null' => ['/broadcasting/auth', new NullBroadcaster()];
    }

    #[DataProvider('endpointsADriverDoesNotOffer')]
    public function test_an_endpoint_the_driver_does_not_offer_is_404(string $path, BroadcasterInterface $broadcaster): void
    {
        $response = $this->kernel($broadcaster)->handle($this->json($path, '{"channel_names":["private-lobby"]}'));

        self::assertSame(404, $response->getStatusCode());
    }

    private function mercure(): MercureBroadcaster
    {
        return new MercureBroadcaster(
            new Http(new MockHttpClient()),
            'http://hub.test/.well-known/mercure',
            'http://hub.test/.well-known/mercure',
            self::SECRET,
            'https://app.test',
        );
    }

    private function centrifugo(): CentrifugoBroadcaster
    {
        return new CentrifugoBroadcaster(new Http(new MockHttpClient()), 'http://centrifugo.test:8000', 'key', self::SECRET);
    }

    private function kernel(BroadcasterInterface $broadcaster): Kernel
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));

        $registry = new BroadcastChannelRegistry();
        $registry->register(OrderChannelAuthorizer::class);
        $app->instance(BroadcastChannelRegistry::class, $registry);
        $app->instance(BroadcasterInterface::class, $broadcaster);
        $app->boot();

        $router = new Router();
        $router->register(BroadcastAuthController::class);

        return new Kernel($app, $router, middlewareGroups: ['broadcasting' => [BroadcastOriginMiddleware::class]]);
    }

    private function json(string $path, string $body): ServerRequest
    {
        return new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], $body);
    }
}
