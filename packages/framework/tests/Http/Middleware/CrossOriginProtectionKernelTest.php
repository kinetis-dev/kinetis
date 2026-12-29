<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use Kinetis\Container\AppScope;
use Kinetis\Http\Middleware\CorsMiddleware;
use Kinetis\Http\Middleware\CrossOriginProtectionMiddleware;
use Kinetis\Http\Routing\Router;
use Kinetis\Testing\TestApplication;
use Kinetis\Testing\TestClient;
use Kinetis\Testing\TestResponse;
use Kinetis\Tests\Http\Fixtures\CrossOriginProtectedController;
use PHPUnit\Framework\TestCase;

/**
 * CrossOriginProtectionMiddleware through a real Kernel, attached the
 * two documented ways: bound and registered on AppScope, and named by a
 * route's #[Middleware].
 */
final class CrossOriginProtectionKernelTest extends TestCase
{
    private const string CROSS_SITE = 'https://evil.example';

    private const string PARTNER = 'https://partner.example';

    /**
     * @param callable(AppScope): void $register
     */
    private static function client(callable $register): TestClient
    {
        $app = new AppScope();
        $register($app);

        $router = new Router();
        $router->register(CrossOriginProtectedController::class);

        return TestApplication::withRouter($router, $app)->client();
    }

    private static function globalClient(): TestClient
    {
        return self::client(static function (AppScope $app): void {
            $app->bind(
                CrossOriginProtectionMiddleware::class,
                static fn (): CrossOriginProtectionMiddleware => new CrossOriginProtectionMiddleware([self::PARTNER]),
            );
            $app->middleware(CrossOriginProtectionMiddleware::class);
        });
    }

    private static function assertRejected(TestResponse $response): void
    {
        $response->assertStatus(403)->assertJson(['error' => 'Cross-origin request rejected.']);
    }

    public function test_global_attachment_refuses_a_cross_site_post(): void
    {
        self::assertRejected(self::globalClient()->post(
            'https://app.example/cross-origin/open',
            headers: ['Sec-Fetch-Site' => 'cross-site', 'Origin' => self::CROSS_SITE],
        ));
    }

    public function test_global_attachment_passes_a_same_origin_post(): void
    {
        $client = self::globalClient();

        $client->post(
            'https://app.example/cross-origin/open',
            headers: ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://app.example'],
        )->assertOk()->assertJsonPath('handled', 'open');

        $client->post(
            'https://app.example/cross-origin/open',
            headers: ['Origin' => 'https://app.example'],
        )->assertOk()->assertJsonPath('handled', 'open');
    }

    public function test_global_attachment_passes_a_cross_site_post_from_a_bound_trusted_origin(): void
    {
        self::globalClient()->post(
            'https://app.example/cross-origin/open',
            headers: ['Sec-Fetch-Site' => 'cross-site', 'Origin' => self::PARTNER],
        )->assertOk();
    }

    /**
     * CorsMiddleware runs outside error handling and every other global
     * middleware, so an origin it allows can read the refusal.
     */
    public function test_the_refusal_carries_cors_headers_when_cors_middleware_is_registered(): void
    {
        $client = self::client(static function (AppScope $app): void {
            $app->bind(CorsMiddleware::class, static fn (): CorsMiddleware => new CorsMiddleware(allowedOrigins: [self::CROSS_SITE]));
            $app->middleware(CorsMiddleware::class);
            $app->middleware(CrossOriginProtectionMiddleware::class);
        });

        $response = $client->post(
            'https://app.example/cross-origin/open',
            headers: ['Sec-Fetch-Site' => 'cross-site', 'Origin' => self::CROSS_SITE],
        );

        self::assertRejected($response);
        $response->assertHeader('Access-Control-Allow-Origin', self::CROSS_SITE);
    }

    public function test_route_attachment_guards_only_its_route(): void
    {
        $client = self::client(static function (): void {});
        $headers = ['Sec-Fetch-Site' => 'cross-site', 'Origin' => self::CROSS_SITE];

        self::assertRejected($client->post('https://app.example/cross-origin/guarded', headers: $headers));
        $client->post('https://app.example/cross-origin/open', headers: $headers)->assertOk();
        $client->post(
            'https://app.example/cross-origin/guarded',
            headers: ['Sec-Fetch-Site' => 'same-origin'],
        )->assertOk()->assertJsonPath('handled', 'guarded');
    }

    /**
     * #[Middleware] names only the class: without a binding it is built
     * with no trusted origins, and an AppScope binding supplies them.
     */
    public function test_route_attachment_uses_the_appscope_binding_for_trusted_origins(): void
    {
        $headers = ['Sec-Fetch-Site' => 'cross-site', 'Origin' => self::PARTNER];

        self::assertRejected(self::client(static function (): void {})->post('https://app.example/cross-origin/guarded', headers: $headers));

        self::client(static function (AppScope $app): void {
            $app->bind(
                CrossOriginProtectionMiddleware::class,
                static fn (): CrossOriginProtectionMiddleware => new CrossOriginProtectionMiddleware([self::PARTNER]),
            );
        })->post('https://app.example/cross-origin/guarded', headers: $headers)->assertOk();
    }
}
