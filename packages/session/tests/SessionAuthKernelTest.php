<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests;

use Kinetis\Config\Config;
use Kinetis\Config\Exception\InvalidConfigValueException;
use Kinetis\Container\AppScope;
use Kinetis\Http\Routing\Router;
use Kinetis\Session\Exception\SessionException;
use Kinetis\Session\Middleware\SessionAuthMiddleware;
use Kinetis\Session\SessionStoreInterface;
use Kinetis\Session\SessionUserProviderInterface;
use Kinetis\Session\Tests\Fixtures\InMemorySessionUsers;
use Kinetis\Session\Tests\Fixtures\ProtectedSessionFixtureController;
use Kinetis\Session\Tests\Fixtures\RecordingSessionStore;
use Kinetis\Session\Tests\Fixtures\SessionAuthWithoutSessionFixtureController;
use Kinetis\Session\Tests\Fixtures\SignInFixtureController;
use Kinetis\Testing\TestApplication;
use Kinetis\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/**
 * SessionAuthMiddleware through a real Kernel behind SessionMiddleware,
 * so a removed sign-in is observed in the store the next request reads.
 */
final class SessionAuthKernelTest extends TestCase
{
    private const string ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private RecordingSessionStore $store;

    private InMemorySessionUsers $users;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new RecordingSessionStore();
        $this->users = new InMemorySessionUsers([7]);
    }

    public function test_a_signed_in_session_reaches_the_handler_as_the_current_user(): void
    {
        $client = $this->client();
        $cookie = self::cookieFrom($client->get('/sign-in/7')->getHeaderLine('Set-Cookie'));

        $client->get('/me', [], ['Cookie' => $cookie])->assertOk()->assertJsonPath('id', 7);
        self::assertSame([7], $this->users->lookups);
    }

    public function test_no_sign_in_is_a_401_without_a_challenge_header(): void
    {
        $response = $this->client()->get('/me');

        $response->assertStatus(401);
        self::assertSame('{"error":"Unauthenticated."}', (string) $response->getBody());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('WWW-Authenticate'));
        self::assertSame('', $response->getHeaderLine('Set-Cookie'), 'a 401 for nobody writes no session');
        self::assertSame([], $this->users->lookups);
    }

    public function test_a_user_the_provider_no_longer_finds_is_signed_out(): void
    {
        $this->store->seed(self::ID, ['_auth' => ['id' => 99, 'at' => \time()], 'theme' => 'dark']);
        $client = $this->client();

        $client->get('/me', [], ['Cookie' => 'kinetis_session=' . self::ID])->assertStatus(401);

        $after = $this->store->read(self::ID);
        self::assertIsArray($after);
        self::assertArrayNotHasKey('_auth', $after);
        self::assertSame('dark', $after['theme']);
        self::assertSame([99], $this->users->lookups);
    }

    public function test_a_sign_in_older_than_the_cap_is_signed_out_without_a_lookup(): void
    {
        $this->store->seed(self::ID, ['_auth' => ['id' => 7, 'at' => \time() - 101]]);
        $client = $this->client(['SESSION_AUTH_LIFETIME' => '100']);

        $client->get('/me', [], ['Cookie' => 'kinetis_session=' . self::ID])->assertStatus(401);

        $after = $this->store->read(self::ID);
        self::assertIsArray($after);
        self::assertArrayNotHasKey('_auth', $after);
        self::assertSame([], $this->users->lookups);
    }

    public function test_a_sign_in_inside_the_cap_passes(): void
    {
        $this->store->seed(self::ID, ['_auth' => ['id' => 7, 'at' => \time() - 90]]);

        $this->client(['SESSION_AUTH_LIFETIME' => '100'])
            ->get('/me', [], ['Cookie' => 'kinetis_session=' . self::ID])
            ->assertOk();
    }

    public function test_the_middleware_without_a_session_is_a_500(): void
    {
        $this->client()->get('/me-without-session')->assertStatus(500);
    }

    public function test_a_non_positive_lifetime_fails_at_construction(): void
    {
        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('SESSION_AUTH_LIFETIME must be a positive number of seconds, got 0.');

        $this->middleware('0');
    }

    public function test_a_non_integer_lifetime_fails_at_construction(): void
    {
        $this->expectException(InvalidConfigValueException::class);
        $this->expectExceptionMessage('SESSION_AUTH_LIFETIME');

        $this->middleware('12h');
    }

    private function middleware(string $lifetime): SessionAuthMiddleware
    {
        $app = new AppScope();
        $app->boot();

        return new SessionAuthMiddleware(
            $app->createRequestScope(),
            $this->users,
            new Config(['SESSION_AUTH_LIFETIME' => $lifetime]),
        );
    }

    /**
     * @param array<string, string> $config
     */
    private function client(array $config = []): TestClient
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['SESSION_SECURE' => 'false', ...$config]));
        $app->instance(SessionStoreInterface::class, $this->store);
        $app->instance(SessionUserProviderInterface::class, $this->users);

        $router = new Router();
        $router->register(SignInFixtureController::class);
        $router->register(ProtectedSessionFixtureController::class);
        $router->register(SessionAuthWithoutSessionFixtureController::class);

        return TestApplication::withRouter($router, $app)->client();
    }

    private static function cookieFrom(string $setCookie): string
    {
        return \explode(';', $setCookie)[0];
    }
}
