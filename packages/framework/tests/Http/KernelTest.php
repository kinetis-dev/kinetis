<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Kinetis\Cache\CacheFormat;
use Kinetis\Cache\CommandCache;
use Kinetis\Cache\CompiledCache;
use Kinetis\Cache\Compiler;
use Kinetis\Cache\EventCache;
use Kinetis\Cache\HttpCache;
use Kinetis\Cache\OpenApiCache;
use Kinetis\Config\Config;
use Kinetis\Http\Middleware\CorsMiddleware;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Container\AppScope;
use Kinetis\Container\Exception\NotFoundException;
use Kinetis\Container\RequestScope;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Http\Kernel;
use Kinetis\Http\RequestMethod;
use Kinetis\Http\OpenApi\DocumentationController;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\OpenApi\OpenApiAccess;
use Kinetis\OpenApi\OpenApiDocumentProvider;
use Kinetis\Runtime\AppEnvironment;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\UnobservableClientConnection;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Http\Fixtures\AppScopedConnectionWatcher;
use Kinetis\Tests\Http\Fixtures\ClientConnectionController;
use Kinetis\Tests\Http\Fixtures\GoneClientConnection;
use Kinetis\Tests\Http\Fixtures\SharedMethodController;
use Kinetis\Tests\Http\Fixtures\SuspendingMiddleware;
use Kinetis\Tests\Fixtures\ThrowingLogger;
use Kinetis\Tests\Http\Fixtures\ClassLevelMiddleware;
use Kinetis\Tests\Http\Fixtures\ConstrainedRouteController;
use Kinetis\Tests\Http\Fixtures\CspNonceController;
use Kinetis\Tests\Http\Fixtures\CurrentUserController;
use Kinetis\Tests\Http\Fixtures\DiscoveredGlobalMiddleware;
use Kinetis\Tests\Http\Fixtures\DisposalRecorder;
use Kinetis\Tests\Http\Fixtures\EventDispatchingController;
use Kinetis\Tests\Http\Fixtures\EventLog;
use Kinetis\Tests\Http\Fixtures\GenericThrowingControllerWithFailingDisposal;
use Kinetis\Tests\Http\Fixtures\GlobalMiddleware;
use Kinetis\Tests\Http\Fixtures\HeadResponseController;
use Kinetis\Tests\Http\Fixtures\HttpStatusThrowingControllerWithFailingDisposal;
use Kinetis\Tests\Http\Fixtures\InstanceRecordingController;
use Kinetis\Tests\Http\Fixtures\InvalidUtf8ThrowingController;
use Kinetis\Tests\Http\Fixtures\MalformedHttpStatusThrowingController;
use Kinetis\Tests\Http\Fixtures\SucceedingControllerWithFailingDisposal;
use Kinetis\Tests\Fixtures\ThrowsAfterFirstResolutionLogger;
use Kinetis\Tests\Http\Fixtures\MethodLevelMiddleware;
use Kinetis\Tests\Http\Fixtures\McpScopedMiddleware;
use Kinetis\Http\Middleware\Exception\UnknownMiddlewareGroupException;
use Kinetis\Tests\Cache\Fixtures\Http\GroupedAdminMiddleware;
use Kinetis\Tests\Cache\Fixtures\Http\GroupedAuthMiddleware;
use Kinetis\Tests\Http\Fixtures\MiddlewareGroupController;
use Kinetis\Tests\Http\Fixtures\MiddlewareTestController;
use Kinetis\Tests\Http\Fixtures\OpenApiScopedMiddleware;
use Kinetis\Tests\Http\Fixtures\PathReportingRequest;
use Kinetis\Tests\Http\Fixtures\PerRequestBindingController;
use Kinetis\Tests\Http\Fixtures\RecordingMiddleware;
use Kinetis\Tests\Http\Fixtures\RequestMethodController;
use Kinetis\Tests\Http\Fixtures\SendOrderConfirmationListener;
use Kinetis\Tests\Http\Fixtures\TelemetryThrowingController;
use Kinetis\Tests\Http\Fixtures\UnknownMiddlewareGroupController;
use Kinetis\Tests\Http\Fixtures\UserController;
use Kinetis\Tests\Http\Fixtures\WorkerInstancesController;
use Kinetis\Tests\Instrumentation\RecordingTelemetry;
use Kinetis\Tests\Instrumentation\ThrowingTelemetry;
use Kinetis\Tests\Mcp\Fixtures\ProgressReportingController;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

require_once __DIR__ . '/Fixtures/gc_collect_cycles_spy.php';

final class KernelTest extends TestCase
{
    /**
     * Dispatcher reads a #[Body] DTO's raw bytes as JSON only under a
     * media type that names JSON, so every request built here carries
     * one; DispatcherTest owns the rejection cases.
     */
    private const array JSON_HEADERS = ['Content-Type' => 'application/json'];

    private function kernel(?OpenApiAccess $access = null): Kernel
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $router->register(DocumentationController::class);

        return new Kernel($app, ($access ?? OpenApiAccess::disabled())->routes($router));
    }

    /**
     * A controller's data return, a factory's response and a 404 leave
     * the Kernel, through the default global middleware and a registered
     * CorsMiddleware, still a BufferedResponse whose rendered lines are
     * its headers, security and CORS headers included.
     */
    public function test_a_kernel_response_keeps_its_rendered_header_lines_through_the_global_middleware(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['SECURITY_CSP' => "script-src 'nonce-{nonce}'"]));
        $app->middleware(CorsMiddleware::class);
        $app->bind(CorsMiddleware::class, static fn () => new CorsMiddleware(allowedOrigins: ['https://example.com']));
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);
        $kernel = new Kernel($app, $router);

        foreach (['/users/7', '/users/7/maybe', '/users/999/maybe', '/missing'] as $path) {
            $response = $kernel->handle(new ServerRequest('GET', $path, ['Origin' => 'https://example.com']));

            self::assertInstanceOf(BufferedResponse::class, $response, $path);
            self::assertTrue($response->hasHeader('X-Content-Type-Options'), $path);
            self::assertStringContainsString("'nonce-", $response->getHeaderLine('Content-Security-Policy'), $path);
            self::assertSame('https://example.com', $response->getHeaderLine('Access-Control-Allow-Origin'), $path);

            $lines = '';

            foreach ($response->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    $lines .= "{$name}: {$value}\r\n";
                }
            }

            self::assertSame($lines, $response->headerLines(), $path);
        }
    }

    /**
     * A request that holds its parsed path is routed on it, and its URI
     * is not built for routing.
     */
    public function test_a_request_holding_its_path_is_routed_on_it_without_its_uri(): void
    {
        $request = new PathReportingRequest('/users/7');

        $response = $this->kernel()->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $request->uriReads);
    }

    /**
     * Every request builds its own controller, which its request scope
     * holds for the rest of that request.
     */
    public function test_each_request_builds_its_own_controller_held_by_its_scope(): void
    {
        InstanceRecordingController::$calls = [];
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(InstanceRecordingController::class);
        $kernel = new Kernel($app, $router);

        $kernel->handle(new ServerRequest('GET', '/recorded-instance'));
        $kernel->handle(new ServerRequest('GET', '/recorded-instance'));

        [[$first, $firstHeld], [$second, $secondHeld]] = InstanceRecordingController::$calls;
        self::assertNotSame($first, $second);
        self::assertSame($first, $firstHeld);
        self::assertSame($second, $secondHeld);
    }

    /**
     * Every request scope answers the Kernel's own Router and OpenAPI
     * document provider, the same instances for every request, as
     * registered ids.
     */
    public function test_every_request_scope_answers_the_kernels_router_and_document_provider(): void
    {
        WorkerInstancesController::$seen = [];
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(WorkerInstancesController::class);
        $kernel = new Kernel($app, $router);

        $kernel->handle(new ServerRequest('GET', '/worker-instances'));
        $kernel->handle(new ServerRequest('GET', '/worker-instances'));

        [$first, $second] = WorkerInstancesController::$seen;
        self::assertSame($router, $first[0]);
        self::assertInstanceOf(OpenApiDocumentProvider::class, $first[1]);
        self::assertSame([true, true, true, true], array_slice($first, 2));
        self::assertSame($first, $second);
    }

    public function test_handles_a_registered_route_end_to_end(): void
    {
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']));

        $response = $this->kernel()->handle($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * Every request's scope comes from AppScope::createRequestScope(), so
     * each registered initializer runs once per request, on a scope of
     * that request's own, disposed when the request is done.
     */
    public function test_each_request_scope_runs_every_registered_initializer_once(): void
    {
        $initialized = [];
        $app = new AppScope();
        $app->onRequestScopeCreated(static function (RequestScope $scope) use (&$initialized): void {
            $initialized[] = $scope;
        });
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $kernel = new Kernel($app, $router);
        $body = json_encode(['name' => 'Alon', 'email' => 'alon@example.com']);

        self::assertSame(201, $kernel->handle(new ServerRequest('POST', '/users', self::JSON_HEADERS, body: $body))->getStatusCode());
        self::assertSame(201, $kernel->handle(new ServerRequest('POST', '/users', self::JSON_HEADERS, body: $body))->getStatusCode());

        self::assertCount(2, $initialized);
        self::assertNotSame($initialized[0], $initialized[1]);
        self::assertTrue($initialized[0]->isDisposed());
        self::assertTrue($initialized[1]->isDisposed());
    }

    public function test_returns_a_404_json_response_for_an_unknown_route(): void
    {
        $response = $this->kernel()->handle(new ServerRequest('GET', '/does-not-exist'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }

    /**
     * A constraint decides routing; the controller parameter's type still
     * decides binding. `1.5` passes the `[0-9.]+` constraint and then
     * fails `int` binding, while `abc` never reaches the controller.
     */
    public function test_a_constraint_miss_is_a_404_and_a_post_match_binding_failure_stays_a_422(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(ConstrainedRouteController::class);
        $kernel = new Kernel($app, $router);

        self::assertSame(404, $kernel->handle(new ServerRequest('GET', '/versions/abc'))->getStatusCode());
        self::assertSame(422, $kernel->handle(new ServerRequest('GET', '/versions/1.5'))->getStatusCode());

        $response = $kernel->handle(new ServerRequest('GET', '/files/docs/guide.md'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['path' => 'docs/guide.md'], json_decode((string) $response->getBody(), true));
    }

    /**
     * A PCRE failure while matching is a server failure, never a false
     * 404. The route's controller is never reached, so it need not exist.
     */
    public function test_a_pcre_failure_while_matching_becomes_a_500_rather_than_a_404(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = Router::fromArray([[
            'httpMethod' => 'GET',
            'pathTemplate' => '/pcre/{value}',
            'controllerClass' => 'App\\Unreached',
            'controllerMethod' => 'm',
            'status' => 200,
            'middleware' => [],
            'where' => ['value' => '(?:a+)+[bc]'],
        ]]);
        $limit = ini_set('pcre.backtrack_limit', '1000');
        self::assertNotFalse($limit);

        try {
            $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/pcre/' . str_repeat('a', 40)));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame(500, $response->getStatusCode());
    }

    public function test_returns_a_405_json_response_for_a_disallowed_method(): void
    {
        $response = $this->kernel()->handle(new ServerRequest('DELETE', '/users'));

        self::assertSame(405, $response->getStatusCode());
    }

    public function test_a_405_response_carries_a_real_allow_header(): void
    {
        $response = $this->kernel()->handle(new ServerRequest('DELETE', '/users'));

        self::assertSame(405, $response->getStatusCode());
        $allowed = array_map('trim', explode(',', $response->getHeaderLine('Allow')));
        // Deterministic and deduplicated regardless of registration
        // order; see Route::compareForMatching()'s own content-based
        // tiebreak. HEAD follows GET: a GET route answers HEAD.
        self::assertSame(['GET', 'HEAD', 'POST'], $allowed);
    }

    /**
     * HEAD reaches the GET route and every error path, and leaves with
     * the GET response's status and headers, the length of the body GET
     * carries, and no body.
     */
    public function test_a_head_response_is_the_get_response_without_its_body(): void
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new InMemoryLogger());
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);
        $router->register(TelemetryThrowingController::class);
        $kernel = new Kernel($app, $router);

        foreach (['/users/7' => 200, '/users/999/maybe' => 404, '/missing' => 404, '/telemetry-throws' => 500] as $path => $status) {
            $get = $kernel->handle(new ServerRequest('GET', $path));
            $head = $kernel->handle(new ServerRequest('HEAD', $path));
            $body = (string) $get->getBody();

            self::assertSame($status, $get->getStatusCode(), $path);
            self::assertSame($status, $head->getStatusCode(), $path);
            self::assertNotSame('', $body, $path);
            self::assertSame((string) \strlen($body), $head->getHeaderLine('Content-Length'), $path);
            self::assertSame('', (string) $head->getBody(), $path);
            self::assertSame($get->withoutHeader('Content-Length')->getHeaders(), $head->withoutHeader('Content-Length')->getHeaders(), $path);
        }
    }

    public function test_a_head_response_keeps_a_declared_content_length_and_a_bodiless_status_gets_none(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(HeadResponseController::class);
        $kernel = new Kernel($app, $router);

        $sized = $kernel->handle(new ServerRequest('HEAD', '/sized'));
        self::assertSame('11', $sized->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $sized->getBody());

        $empty = $kernel->handle(new ServerRequest('HEAD', '/no-content'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertFalse($empty->hasHeader('Content-Length'));
    }

    public function test_each_handled_request_gets_an_independent_request_scope(): void
    {
        $kernel = $this->kernel();

        $first = $kernel->handle(new ServerRequest('GET', '/users/1'));
        $second = $kernel->handle(new ServerRequest('GET', '/users/2'));

        self::assertSame(['id' => 1], json_decode((string) $first->getBody(), true));
        self::assertSame(['id' => 2], json_decode((string) $second->getBody(), true));
    }

    public function test_handles_a_body_dto_with_an_asymmetric_visibility_property(): void
    {
        $request = new ServerRequest('PATCH', '/users/1/status', self::JSON_HEADERS, body: json_encode(['status' => 'active']));

        $response = $this->kernel()->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 1, 'status' => 'active'], json_decode((string) $response->getBody(), true));
    }

    public function test_serves_the_openapi_document_at_openapi_json(): void
    {
        $response = $this->kernel(OpenApiAccess::enabled())->handle(new ServerRequest('GET', '/openapi.json'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));

        $spec = json_decode((string) $response->getBody(), true);
        self::assertSame('3.2.0', $spec['openapi']);
        self::assertArrayHasKey('/users', $spec['paths']);
    }

    public function test_serves_the_swagger_ui_page_at_docs(): void
    {
        $response = $this->kernel(OpenApiAccess::enabled())->handle(new ServerRequest('GET', '/openapi'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('swagger-ui', (string) $response->getBody());
    }

    /**
     * The page loads Swagger UI from a CDN, so an application-wide
     * `script-src 'self'` would block it. It carries its own policy
     * instead, and the nonce in that policy has to be the nonce on the
     * inline script that starts the viewer; a mismatch is a page that
     * silently does nothing.
     */
    public function test_the_docs_page_carries_a_policy_matching_its_own_inline_script(): void
    {
        $response = $this->kernel(OpenApiAccess::enabled())->handle(new ServerRequest('GET', '/openapi'));
        $csp = $response->getHeaderLine('Content-Security-Policy');
        $body = (string) $response->getBody();

        self::assertMatchesRegularExpression("/script-src 'nonce-[^']+' https:\/\/cdn\.jsdelivr\.net/", $csp);
        self::assertStringContainsString('https://cdn.jsdelivr.net', $csp);
        // The viewer fetches /openapi.json, and nothing else.
        self::assertStringContainsString("connect-src 'self'", $csp);

        preg_match("/script-src 'nonce-([^']+)'/", $csp, $m);
        self::assertNotEmpty($m[1] ?? '');
        self::assertStringContainsString('nonce="' . $m[1] . '"', $body);
    }

    public function test_each_docs_request_gets_a_fresh_nonce(): void
    {
        $kernel = $this->kernel(OpenApiAccess::enabled());

        $first = $kernel->handle(new ServerRequest('GET', '/openapi'))->getHeaderLine('Content-Security-Policy');
        $second = $kernel->handle(new ServerRequest('GET', '/openapi'))->getHeaderLine('Content-Security-Policy');

        self::assertNotSame($first, $second);
    }

    /**
     * The whole point: an application that sets a strict policy keeps it
     * everywhere except this one page, which would otherwise be broken
     * by the framework's own security guidance.
     */
    public function test_an_application_wide_policy_does_not_override_the_docs_page(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([
            'APP_ENV' => 'development',
            'OPENAPI_ENVIRONMENTS' => 'development',
            'SECURITY_CSP' => "default-src 'self'; script-src 'self'",
        ]));
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $router->register(DocumentationController::class);
        $kernel = new Kernel($app, OpenApiAccess::enabled()->routes($router));

        $docs = $kernel->handle(new ServerRequest('GET', '/openapi'));
        self::assertStringContainsString('cdn.jsdelivr.net', $docs->getHeaderLine('Content-Security-Policy'));

        // Every other route still gets the application's own policy.
        $route = $kernel->handle(new ServerRequest('GET', '/users/1'));
        self::assertSame("default-src 'self'; script-src 'self'", $route->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * The nonce reaches the controller through the whole pipeline (the
     * outermost middleware sets it before the request scope exists), and
     * the markup it writes matches the header the response is sent with.
     */
    public function test_a_controller_writes_the_csp_nonce_its_response_is_sent_with(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['SECURITY_CSP' => "script-src 'nonce-{nonce}'"]));
        $app->boot();

        $router = new Router();
        $router->register(CspNonceController::class);
        $response = new Kernel($app, $router)->handle(new ServerRequest('GET', '/csp-nonce'));

        self::assertSame(1, preg_match("~^script-src 'nonce-([^']+)'$~", $response->getHeaderLine('Content-Security-Policy'), $match));
        self::assertSame("<script nonce=\"{$match[1]}\">start();</script>", (string) $response->getBody());
    }

    public function test_openapi_routes_can_be_disabled(): void
    {
        $response = $this->kernel(OpenApiAccess::disabled())->handle(new ServerRequest('GET', '/openapi.json'));

        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * @param array<string, string> $config
     */
    private function kernelWithConfig(array $config): Kernel
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config($config));
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $router->register(DocumentationController::class);

        return new Kernel($app, OpenApiAccess::fromConfig(new Config($config))->routes($router));
    }

    public function test_openapi_routes_are_blocked_when_no_environments_are_configured(): void
    {
        foreach (['/openapi.json', '/openapi'] as $path) {
            $response = $this->kernelWithConfig(['APP_ENV' => 'development'])->handle(new ServerRequest('GET', $path));

            // 404 rather than 403: a blocked path is absent from the
            // route table, so nothing confirms it would exist elsewhere.
            self::assertSame(404, $response->getStatusCode(), $path);
        }
    }

    public function test_openapi_routes_are_served_in_an_environment_the_configuration_names(): void
    {
        $kernel = $this->kernelWithConfig([
            'APP_ENV' => 'staging',
            'OPENAPI_ENVIRONMENTS' => 'development, staging',
        ]);

        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/openapi.json'))->getStatusCode());
        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/openapi'))->getStatusCode());
    }

    public function test_openapi_routes_stay_blocked_in_an_environment_the_configuration_omits(): void
    {
        $kernel = $this->kernelWithConfig([
            'APP_ENV' => 'production',
            'OPENAPI_ENVIRONMENTS' => 'development',
        ]);

        self::assertSame(404, $kernel->handle(new ServerRequest('GET', '/openapi.json'))->getStatusCode());
    }

    /**
     * AppEnvironment::detect() reads an absent APP_ENV as production, so
     * naming production has to cover a deployment that sets nothing.
     */
    public function test_an_absent_app_env_counts_as_production(): void
    {
        $kernel = $this->kernelWithConfig(['OPENAPI_ENVIRONMENTS' => 'production']);

        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/openapi.json'))->getStatusCode());
    }

    public function test_environment_names_are_matched_ignoring_case_and_surrounding_space(): void
    {
        $kernel = $this->kernelWithConfig([
            'APP_ENV' => 'Staging',
            'OPENAPI_ENVIRONMENTS' => "  STAGING ,\tdevelopment",
        ]);

        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/openapi.json'))->getStatusCode());
    }

    /**
     * An empty or comma-only list names no environment, which must not
     * collapse into "matches the one whose name is also empty".
     */
    public function test_a_list_that_names_nothing_blocks_everywhere(): void
    {
        foreach (['', '   ', ',', ' , '] as $list) {
            $kernel = $this->kernelWithConfig(['APP_ENV' => 'production', 'OPENAPI_ENVIRONMENTS' => $list]);

            self::assertSame(
                404,
                $kernel->handle(new ServerRequest('GET', '/openapi.json'))->getStatusCode(),
                var_export($list, true),
            );
        }
    }

    public function test_forces_a_gc_cycle_at_the_end_of_a_request_when_cycle_collection_is_on(): void
    {
        $GLOBALS['kinetisGcCollectCyclesCallCount'] = 0;

        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);

        (new Kernel($app, $router, collectsCyclesAfterRequest: true))->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame(1, $GLOBALS['kinetisGcCollectCyclesCallCount']);
    }

    public function test_does_not_force_a_gc_cycle_when_cycle_collection_is_off(): void
    {
        $GLOBALS['kinetisGcCollectCyclesCallCount'] = 0;

        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);

        (new Kernel($app, $router, collectsCyclesAfterRequest: false))->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame(0, $GLOBALS['kinetisGcCollectCyclesCallCount']);
    }

    // --- The client connection ---

    /**
     * The connection passed with a request is what that request's
     * controller reads, through its constructor and through a
     * route-method parameter alike, and the next call on the same Kernel
     * reads its own.
     */
    public function test_each_request_reads_the_client_connection_passed_with_it(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(ClientConnectionController::class);
        $kernel = new Kernel($app, $router);
        $request = new ServerRequest('GET', '/client-connection');

        $gone = $kernel->handle($request, new GoneClientConnection());
        $connected = $kernel->handle($request, new UnobservableClientConnection());
        $goneAgain = $kernel->handle($request, new GoneClientConnection());

        self::assertSame(['constructor' => true, 'parameter' => true], json_decode((string) $gone->getBody(), true));
        self::assertSame(['constructor' => false, 'parameter' => false], json_decode((string) $connected->getBody(), true));
        self::assertSame(['constructor' => true, 'parameter' => true], json_decode((string) $goneAgain->getBody(), true));
    }

    /**
     * A request suspended inside global middleware resumes with its own
     * request and connection after another request has run to completion
     * on the same Kernel.
     */
    public function test_a_request_suspended_in_middleware_keeps_its_own_request_and_connection(): void
    {
        $app = new AppScope();
        $app->middleware(SuspendingMiddleware::class);
        $app->boot();
        $router = new Router();
        $router->register(ClientConnectionController::class);
        $kernel = new Kernel($app, $router);

        $suspended = new \Fiber(static fn (): ResponseInterface => $kernel->handle(
            new ServerRequest('GET', '/client-connection', ['X-Suspend' => '1', 'X-Request-Id' => 'first']),
            new GoneClientConnection(),
        ));
        $suspended->start();
        self::assertTrue($suspended->isSuspended());

        $second = $kernel->handle(
            new ServerRequest('GET', '/client-connection', ['X-Request-Id' => 'second']),
            new UnobservableClientConnection(),
        );
        $suspended->resume();
        $first = $suspended->getReturn();
        self::assertInstanceOf(ResponseInterface::class, $first);

        self::assertSame('second', $second->getHeaderLine('X-Request-Id'));
        self::assertSame(['constructor' => false, 'parameter' => false], json_decode((string) $second->getBody(), true));
        self::assertSame('first', $first->getHeaderLine('X-Request-Id'));
        self::assertSame(['constructor' => true, 'parameter' => true], json_decode((string) $first->getBody(), true));
    }

    /**
     * Two requests both suspended inside the shared global pipeline, and
     * resumed in the opposite order to the one they entered in, each
     * reach the controller with their own connection.
     */
    public function test_two_requests_interleaved_in_fibers_each_reach_dispatch_with_their_own_connection(): void
    {
        $app = new AppScope();
        $app->middleware(SuspendingMiddleware::class);
        $app->boot();
        $router = new Router();
        $router->register(ClientConnectionController::class);
        $kernel = new Kernel($app, $router);
        $handle = static fn (string $id, ClientConnectionInterface $connection): \Fiber => new \Fiber(
            static fn (): ResponseInterface => $kernel->handle(
                new ServerRequest('GET', '/client-connection', ['X-Suspend' => '1', 'X-Request-Id' => $id]),
                $connection,
            ),
        );

        $gone = $handle('gone', new GoneClientConnection());
        $connected = $handle('connected', new UnobservableClientConnection());
        $gone->start();
        $connected->start();
        self::assertTrue($gone->isSuspended() && $connected->isSuspended());

        $connected->resume();
        $gone->resume();

        foreach ([[$gone, 'gone', true], [$connected, 'connected', false]] as [$fiber, $id, $isGone]) {
            $response = $fiber->getReturn();
            self::assertInstanceOf(ResponseInterface::class, $response);
            self::assertSame($id, $response->getHeaderLine('X-Request-Id'));
            self::assertSame(['constructor' => $isGone, 'parameter' => $isGone], json_decode((string) $response->getBody(), true));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function requestMethods(): iterable
    {
        yield 'GET' => ['GET', 'GET safe'];
        yield 'HEAD' => ['HEAD', 'HEAD safe'];
        yield 'OPTIONS' => ['OPTIONS', 'OPTIONS safe'];
        yield 'QUERY' => ['QUERY', 'QUERY safe'];
        yield 'POST' => ['POST', 'POST unsafe'];
        yield 'PUT' => ['PUT', 'PUT unsafe'];
        yield 'PATCH' => ['PATCH', 'PATCH unsafe'];
        yield 'DELETE' => ['DELETE', 'DELETE unsafe'];
    }

    #[DataProvider('requestMethods')]
    public function test_every_request_scope_holds_the_request_method_and_whether_it_is_safe(string $method, string $expected): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(RequestMethodController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest($method, '/request-method'));

        self::assertSame($expected, $response->getHeaderLine('X-Request-Method'));
    }

    /**
     * A job, a command and an MCP message each run on a scope straight
     * from AppScope::createRequestScope(), which holds no request method,
     * and the application scope has none either.
     */
    public function test_a_scope_the_kernel_did_not_create_holds_no_request_method(): void
    {
        $app = new AppScope();
        $app->boot();
        (new Kernel($app, new Router()))->handle(new ServerRequest('GET', '/anything'));

        self::assertFalse($app->createRequestScope()->isRegistered(RequestMethod::class));
        self::assertFalse($app->has(RequestMethod::class));
    }

    public function test_a_request_handled_without_a_client_connection_never_reports_the_client_gone(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(ClientConnectionController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/client-connection'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['constructor' => false, 'parameter' => false], json_decode((string) $response->getBody(), true));
    }

    /**
     * The answer is about one request, so the application scope cannot
     * supply it, neither directly nor to a service it owns.
     */
    public function test_the_client_connection_is_not_resolvable_from_the_application_scope(): void
    {
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Development);
        $app->bind(AppScopedConnectionWatcher::class);
        $app->boot();
        $router = new Router();
        $router->register(ClientConnectionController::class);
        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/client-connection/app-scoped'), new GoneClientConnection());

        self::assertSame(500, $response->getStatusCode());
        /** @var array{message: string} $body */
        $body = json_decode((string) $response->getBody(), true);
        self::assertStringContainsString(ClientConnectionInterface::class, $body['message']);

        $this->expectException(NotFoundException::class);
        $app->get(ClientConnectionInterface::class);
    }

    /**
     * Without an HttpCache each route keeps its own derived binding plan,
     * so two routes to one method bind their own parameters on every
     * request, in either order.
     */
    public function test_two_routes_to_one_method_bind_their_own_parameters_on_every_request(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(SharedMethodController::class);
        $requests = [['PUT', '/shared', 'none'], ['GET', '/shared/7', '7'], ['PUT', '/shared/', 'none'], ['GET', '/shared/8', '8']];

        foreach ([$requests, array_reverse($requests)] as $order) {
            $kernel = new Kernel($app, $router);

            foreach ($order as [$method, $path, $id]) {
                $response = $kernel->handle(new ServerRequest($method, $path));

                self::assertSame(200, $response->getStatusCode(), "{$method} {$path}");
                self::assertSame(['id' => $id], json_decode((string) $response->getBody(), true), "{$method} {$path}");
            }
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function planSources(): iterable
    {
        yield 'live plans' => [false];
        yield 'compiled plans' => [true];
    }

    /**
     * Requests to one route, and to another method of the same controller,
     * each bind their own path parameter, query value, body and
     * request-scoped service, through the controller's constructor and a
     * method parameter alike, however often the route was served before.
     */
    #[DataProvider('planSources')]
    public function test_every_request_binds_its_own_arguments_and_request_scoped_services(bool $compiled): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(PerRequestBindingController::class);
        $kernel = new Kernel($app, $router, httpCache: $compiled ? (new Compiler())->compile($router)->http : null);
        $update = static fn (int $id, string $tag, string $title, ?string $subtitle, string $user): ResponseInterface => $kernel->handle(new ServerRequest(
            'PATCH',
            "/per-request/{$id}?tag={$tag}",
            [...self::JSON_HEADERS, 'X-User' => $user],
            json_encode(['title' => $title, 'subtitle' => $subtitle], JSON_THROW_ON_ERROR),
        ));

        $responses = [
            $update(1, 'first', 'One', 'sub', 'alice'),
            $update(2, 'second', 'Two', null, 'bob'),
            $kernel->handle(new ServerRequest('GET', '/per-request/abc/other', ['X-User' => 'carol'])),
            $update(3, 'third', 'Three', 'again', 'dave'),
        ];

        self::assertSame([
            ['id' => 1, 'tag' => 'first', 'title' => 'One', 'subtitle' => 'sub', 'constructedUser' => 'alice', 'user' => 'alice'],
            ['id' => 2, 'tag' => 'second', 'title' => 'Two', 'subtitle' => null, 'constructedUser' => 'bob', 'user' => 'bob'],
            ['method' => 'other', 'id' => 'abc', 'tag' => null, 'user' => 'carol'],
            ['id' => 3, 'tag' => 'third', 'title' => 'Three', 'subtitle' => 'again', 'constructedUser' => 'dave', 'user' => 'dave'],
        ], array_map(static fn (ResponseInterface $response): mixed => json_decode((string) $response->getBody(), true), $responses));
    }

    public function test_dispatch_uses_the_compiled_binding_plan_end_to_end(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        $compiler = new Compiler();
        $compiled = $compiler->compile($router);

        $kernel = new Kernel($app, $router, httpCache: $compiled->http);
        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']));

        $response = $kernel->handle($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * The media-type check lives in Dispatcher rather than in a binding
     * plan, so a compiled plan refuses an unreadable typed body on the
     * same terms live dispatch does.
     */
    public function test_compiled_dispatch_refuses_a_typed_body_under_an_unsupported_media_type(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        $compiled = new Compiler()->compile($router);

        $kernel = new Kernel($app, $router, httpCache: $compiled->http);
        $request = new ServerRequest(
            'POST',
            '/users',
            ['Content-Type' => 'text/plain'],
            body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']),
        );

        $response = $kernel->handle($request);

        self::assertSame(415, $response->getStatusCode());
    }

    protected function setUp(): void
    {
        RecordingMiddleware::$log = [];
    }

    /**
     * Telemetry::global() is a real per-process singleton; any test
     * that swaps in a custom backend must restore a clean one afterward,
     * or a later, unrelated test would silently observe it.
     */
    protected function tearDown(): void
    {
        Telemetry::global()->swap(new NullTelemetry());
    }

    /**
     * Without a backend the request path makes no hook call; a backend
     * swapped in between requests traces the next one in full, and
     * swapping the no-op backend back stops it again.
     */
    public function test_a_swapped_backend_traces_the_next_request_and_the_no_op_one_stops_it(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);
        $kernel = new Kernel($app, $router);
        $telemetry = Telemetry::global();

        self::assertFalse($telemetry->enabled());
        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/users/1'))->getStatusCode());

        $recording = new RecordingTelemetry();
        $telemetry->swap($recording);
        $kernel->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame([
            'requestStarted',
            // The three fixed global middleware and the application's own.
            'middlewareEntered',
            'middlewareEntered',
            'middlewareEntered',
            'middlewareEntered',
            'routeMatchStarted',
            'routeMatchEnded',
            'controllerInvoked',
            'controllerReturned',
            'responseEncodingStarted',
            'responseEncodingEnded',
            'middlewareExited',
            'middlewareExited',
            'middlewareExited',
            'middlewareExited',
            'requestEnded',
        ], array_values(array_filter(
            array_column($recording->calls, 0),
            static fn (string $hook): bool => $hook !== 'phase',
        )));
        self::assertSame(['controllerInvoked', [UserController::class, 'show']], $recording->firstCall('controllerInvoked'));

        $telemetry->swap(new NullTelemetry());
        $calls = count($recording->calls);
        $kernel->handle(new ServerRequest('GET', '/users/1'));

        self::assertFalse($telemetry->enabled());
        self::assertCount($calls, $recording->calls);
    }

    public function test_global_middleware_runs_for_a_matched_route(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        (new Kernel($app, $router))->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame([GlobalMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_global_middleware_runs_even_for_a_request_that_matches_no_route(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $router = new Router();

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/does-not-exist'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([GlobalMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_discovered_global_middleware_runs_for_a_matched_route(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        $kernel = new Kernel($app, $router, discoveredGlobalMiddleware: [DiscoveredGlobalMiddleware::class]);
        $kernel->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame([DiscoveredGlobalMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_explicit_global_middleware_runs_more_outer_than_discovered_middleware(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        $kernel = new Kernel($app, $router, discoveredGlobalMiddleware: [DiscoveredGlobalMiddleware::class]);
        $kernel->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame([GlobalMiddleware::class, DiscoveredGlobalMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_a_class_registered_both_explicitly_and_as_discovered_runs_only_once(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);

        // The exact same class both explicitly registered and reported as
        // discovered; GlobalMiddlewareDiscovery would produce this if the
        // class also happened to carry #[AsGlobalMiddleware]. Discovery
        // must never add a second copy of a class already explicit.
        $kernel = new Kernel($app, $router, discoveredGlobalMiddleware: [GlobalMiddleware::class]);
        $kernel->handle(new ServerRequest('GET', '/users/1'));

        self::assertSame([GlobalMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_route_middleware_runs_class_level_then_method_level_after_global_middleware(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [GlobalMiddleware::class, ClassLevelMiddleware::class, MethodLevelMiddleware::class],
            RecordingMiddleware::$log,
        );
    }

    public function test_route_middleware_does_not_run_for_a_different_route_on_the_same_controller(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test/short-circuit'));

        // #[Middleware(ClassLevelMiddleware::class)] is on the controller,
        // so it still runs here too; only MethodLevelMiddleware (attached
        // to a different method) must be absent.
        self::assertSame([ClassLevelMiddleware::class], RecordingMiddleware::$log);
    }

    public function test_a_route_middleware_can_short_circuit_before_the_controller_runs(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test/short-circuit'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'short-circuited'], json_decode((string) $response->getBody(), true));
    }

    public function test_an_uncaught_exception_from_a_controller_becomes_a_500_instead_of_propagating(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test/throws'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Internal server error.'],
            json_decode((string) $response->getBody(), true),
        );
    }

    public function test_a_consumer_registered_logger_receives_the_exception_end_to_end(): void
    {
        $logger = new InMemoryLogger();

        $app = new AppScope();
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test/throws'));

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
    }

    public function test_an_http_status_exception_from_a_controller_becomes_its_own_status_end_to_end(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test/throws-http-status'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'bad input'], json_decode((string) $response->getBody(), true));
    }

    public function test_middleware_can_register_a_current_user_the_controller_then_receives(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(CurrentUserController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/me'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['userId' => 'user-42'], json_decode((string) $response->getBody(), true));
    }

    public function test_a_controller_can_dispatch_an_event_a_registered_listener_receives(): void
    {
        $registry = new EventListenerRegistry();
        $registry->register(SendOrderConfirmationListener::class);

        $log = new EventLog();

        $app = new AppScope();
        $app->instance(EventListenerRegistry::class, $registry);
        $app->instance(EventLog::class, $log);
        $app->boot();

        $router = new Router();
        $router->register(EventDispatchingController::class);

        $response = (new Kernel($app, $router))->handle(new ServerRequest('POST', '/orders'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame([42], $log->orderIds);
    }

    /**
     * @return array<string, list<class-string>>
     */
    private function middlewareGroups(): array
    {
        return ['admin' => [GroupedAuthMiddleware::class, GroupedAdminMiddleware::class]];
    }

    public function test_a_group_reference_runs_every_member_in_the_groups_own_order(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareGroupController::class);

        $kernel = new Kernel($app, $router, middlewareGroups: $this->middlewareGroups());
        $response = $kernel->handle(new ServerRequest('GET', '/groups/admin'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [GroupedAuthMiddleware::class, GroupedAdminMiddleware::class],
            RecordingMiddleware::$log,
        );
    }

    public function test_a_group_expands_in_place_preserving_declaration_order_around_it(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareGroupController::class);

        $kernel = new Kernel($app, $router, middlewareGroups: $this->middlewareGroups());
        $kernel->handle(new ServerRequest('GET', '/groups/mixed'));

        // #[Middleware(MethodLevelMiddleware::class)] is declared before
        // #[Middleware('@admin')], so it runs first and the group's own
        // members follow, in the group's order.
        self::assertSame(
            [MethodLevelMiddleware::class, GroupedAuthMiddleware::class, GroupedAdminMiddleware::class],
            RecordingMiddleware::$log,
        );
    }

    /**
     * The expansion is kept per route after its first request: a second
     * request runs the same order, and a Kernel built with other groups
     * over the very same routes expands them its own way.
     */
    public function test_a_routes_expansion_is_reused_and_follows_its_kernels_own_groups(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareGroupController::class);
        $kernel = new Kernel($app, $router, middlewareGroups: $this->middlewareGroups());
        $expected = [MethodLevelMiddleware::class, GroupedAuthMiddleware::class, GroupedAdminMiddleware::class];

        $kernel->handle(new ServerRequest('GET', '/groups/mixed'));
        self::assertSame($expected, RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/groups/mixed'));
        self::assertSame($expected, RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $regrouped = new Kernel($app, $router, middlewareGroups: ['admin' => [GroupedAdminMiddleware::class]]);
        $regrouped->handle(new ServerRequest('GET', '/groups/mixed'));
        self::assertSame([MethodLevelMiddleware::class, GroupedAdminMiddleware::class], RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/groups/mixed'));
        self::assertSame($expected, RecordingMiddleware::$log);
    }

    public function test_a_reference_to_an_undeclared_group_fails_when_the_kernel_is_constructed(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UnknownMiddlewareGroupController::class);

        // Thrown at construction, not on the request that happens to hit
        // the offending route, the whole point of validating up front.
        $this->expectException(UnknownMiddlewareGroupException::class);

        new Kernel($app, $router, middlewareGroups: $this->middlewareGroups());
    }

    public function test_the_unknown_group_error_names_the_group_and_the_route_that_referenced_it(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(UnknownMiddlewareGroupController::class);

        try {
            new Kernel($app, $router, middlewareGroups: $this->middlewareGroups());
            self::fail('Expected an UnknownMiddlewareGroupException.');
        } catch (UnknownMiddlewareGroupException $e) {
            self::assertStringContainsString('does-not-exist', $e->getMessage());
            self::assertStringContainsString('UnknownMiddlewareGroupController', $e->getMessage());
            self::assertStringContainsString('unknown', $e->getMessage());
        }
    }

    public function test_routes_with_no_group_references_need_no_groups_configured_at_all(): void
    {
        $app = new AppScope();
        $app->boot();

        $router = new Router();
        $router->register(MiddlewareTestController::class);

        // No middlewareGroups argument; plain class-string references
        // are unaffected by the feature existing.
        $response = (new Kernel($app, $router))->handle(new ServerRequest('GET', '/middleware-test'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [ClassLevelMiddleware::class, MethodLevelMiddleware::class],
            RecordingMiddleware::$log,
        );
    }

    public function test_discovered_openapi_middleware_runs_for_both_openapi_json_and_docs_only(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);
        $router->register(DocumentationController::class);

        $kernel = new Kernel($app, OpenApiAccess::enabled()->routes($router), discoveredOpenApiMiddleware: [OpenApiScopedMiddleware::class]);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame([OpenApiScopedMiddleware::class], RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/openapi'));
        self::assertSame([OpenApiScopedMiddleware::class], RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/users/1'));
        self::assertSame([], RecordingMiddleware::$log);
    }

    /**
     * The explicit counterpart to the discovered case above.
     * AppScope::openApiMiddleware() registrations are invisible to
     * discovery, so Kernel folds them into the same `openapi` group the
     * controller references; without that, an explicitly registered
     * class would silently never run.
     */
    public function test_explicitly_registered_openapi_middleware_runs_on_the_documentation_routes(): void
    {
        $app = new AppScope();
        $app->openApiMiddleware(OpenApiScopedMiddleware::class);
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $router->register(DocumentationController::class);

        $kernel = new Kernel($app, OpenApiAccess::enabled()->routes($router));

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame([OpenApiScopedMiddleware::class], RecordingMiddleware::$log);

        // And nowhere else.
        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/users/1'));
        self::assertSame([], RecordingMiddleware::$log);
    }

    /**
     * A real, successful request survives a failing telemetry backend:
     * Telemetry itself (see Kernel::dispatchCore()'s routeMatchStarted()/
     * routeMatchEnded() calls, and Dispatcher's own) contains every
     * backend failure, so the real response comes through unaffected.
     */
    public function test_a_successful_response_survives_a_failing_telemetry_backend(): void
    {
        Telemetry::global()->swap(new ThrowingTelemetry());

        $request = new ServerRequest('POST', '/users', self::JSON_HEADERS, body: json_encode(['name' => 'Alon', 'email' => 'alon@example.com']));

        $response = $this->kernel()->handle($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * A controller's own exception must survive too, not be replaced by
     * the telemetry backend's own failure; Dispatcher's
     * controllerInvoked()/controllerReturned() pair is exactly the call
     * site this hazard threatens: controllerReturned($token, $e) runs
     * inside the catch block, immediately before `throw $e;`.
     */
    public function test_a_controllers_own_exception_survives_a_failing_telemetry_backend(): void
    {
        Telemetry::global()->swap(new ThrowingTelemetry());

        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Development);
        $app->boot();

        $router = new Router();
        $router->register(TelemetryThrowingController::class);

        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/telemetry-throws'));

        self::assertSame(500, $response->getStatusCode());

        /** @var array{exception: string, message: string} $body */
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(RuntimeException::class, $body['exception']);
        self::assertSame('the real controller failure', $body['message'], 'the real controller exception, not the telemetry backend\'s own failure, is what reached ExceptionHandlerMiddleware');
    }

    /**
     * The real ExceptionHandlerMiddleware/Kernel boundary, not the
     * middleware unit alone: a controller's own exception must still
     * become the promised generic production 500 even when the
     * consumer-registered LoggerInterface itself throws while
     * ExceptionHandlerMiddleware tries to log it; see SafeLogger.
     */
    public function test_a_controllers_own_exception_still_becomes_a_production_500_when_the_logger_itself_throws(): void
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new ThrowingLogger());
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->boot();

        $router = new Router();
        $router->register(TelemetryThrowingController::class);

        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/telemetry-throws'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['error' => 'Internal server error.'], json_decode((string) $response->getBody(), true));
    }

    /**
     * The development counterpart: the detailed 500 body must still come
     * back, not an escaped exception from the logger, and not an escaped
     * JsonException either.
     */
    public function test_a_controllers_own_exception_still_becomes_a_development_500_when_the_logger_itself_throws(): void
    {
        $app = new AppScope();
        $app->instance(LoggerInterface::class, new ThrowingLogger());
        $app->instance(AppEnvironment::class, AppEnvironment::Development);
        $app->boot();

        $router = new Router();
        $router->register(TelemetryThrowingController::class);

        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/telemetry-throws'));

        self::assertSame(500, $response->getStatusCode());

        /** @var array{exception: string, message: string} $body */
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(RuntimeException::class, $body['exception']);
        self::assertSame('the real controller failure', $body['message']);
    }

    /**
     * A real exception message that is not valid UTF-8 must still
     * produce a parseable development 500 body, not an uncaught
     * JsonException from inside ExceptionHandlerMiddleware's own catch
     * handler, the real end-to-end path, not ErrorResponse in
     * isolation.
     */
    public function test_a_development_500_for_an_invalid_utf8_message_is_valid_json(): void
    {
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Development);
        $app->boot();

        $router = new Router();
        $router->register(InvalidUtf8ThrowingController::class);

        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/invalid-utf8-throws'));

        self::assertSame(500, $response->getStatusCode());

        $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(RuntimeException::class, $decoded['exception']);
        // The exact, deterministic result of JSON_INVALID_UTF8_SUBSTITUTE;
        // see ErrorResponseTest's own identical assertion for why this
        // is the precise string, not an approximate one.
        self::assertSame("bad: \u{FFFD}( end", $decoded['message']);
    }

    /**
     * The real Kernel/ExceptionHandlerMiddleware boundary, not the
     * middleware unit alone: a real HttpStatusExceptionInterface
     * implementation whose own httpStatus() throws must still become
     * the generic 500 rather than escaping Kernel::handle() entirely,
     * the exact defect a naive pair of sibling catch clauses would
     * reintroduce. Uses real application/fixture code implementing the
     * interface, not a weakened stand-in.
     */
    public function test_a_broken_http_status_exception_cannot_escape_the_full_kernel_boundary(): void
    {
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->boot();

        $router = new Router();
        $router->register(MalformedHttpStatusThrowingController::class);

        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new ServerRequest('GET', '/malformed-http-status-throws'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['error' => 'Internal server error.'], json_decode((string) $response->getBody(), true));
    }

    /**
     * A route/controller failure already in flight must never be replaced
     * by a disposal failure on top of it; see Kernel::disposeScope()'s
     * own docblock. A declared HttpStatusExceptionInterface's real status
     * and message must survive intact; the disposal failure is logged
     * separately, and RequestScope::dispose()'s own "every callback
     * runs, even after an earlier one throws" guarantee still holds.
     */
    public function test_a_declared_http_status_is_retained_even_when_disposal_also_fails(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $logger = new InMemoryLogger();
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $router = new Router();
        $router->register(HttpStatusThrowingControllerWithFailingDisposal::class);

        $kernel = new Kernel($app, $router);
        $response = $kernel->handle(new ServerRequest('GET', '/http-status-throws-with-failing-disposal'));

        self::assertSame(400, $response->getStatusCode(), 'the declared status must survive a disposal failure on top of it');
        self::assertSame(['error' => 'declared client error'], json_decode((string) $response->getBody(), true));

        self::assertTrue(DisposalRecorder::$secondRan, 'a later dispose callback still ran despite an earlier one throwing');
        self::assertNotNull(DisposalRecorder::$scope);
        self::assertTrue(DisposalRecorder::$scope->isDisposed());

        $errors = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'error'));
        self::assertCount(1, $errors, 'a well-formed HttpStatusExceptionInterface is never logged as a framework failure; only the disposal failure is');
        self::assertSame('dispose callback failed', $errors[0]['context']['message']);
    }

    /**
     * A generic controller failure already in flight must remain the
     * exception ExceptionHandlerMiddleware reports, even when disposal
     * also fails; the disposal failure is logged separately, alongside
     * the controller's own real failure, never replacing it.
     */
    public function test_a_generic_controller_failure_is_still_reported_even_when_disposal_also_fails(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $logger = new InMemoryLogger();
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $router = new Router();
        $router->register(GenericThrowingControllerWithFailingDisposal::class);

        $kernel = new Kernel($app, $router);
        $response = $kernel->handle(new ServerRequest('GET', '/generic-throws-with-failing-disposal'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['error' => 'Internal server error.'], json_decode((string) $response->getBody(), true), 'production keeps the generic body regardless of which failure produced it');

        self::assertTrue(DisposalRecorder::$secondRan, 'a later dispose callback still ran despite an earlier one throwing');
        self::assertNotNull(DisposalRecorder::$scope);
        self::assertTrue(DisposalRecorder::$scope->isDisposed());

        $errors = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'error'));
        self::assertCount(2, $errors, 'one entry for the controller\'s own real failure, one for the disposal failure; neither replaces the other');
        self::assertTrue(
            array_any($errors, static fn (array $r): bool => ($r['context']['message'] ?? null) === 'the controller itself failed'),
            'the controller\'s own real failure is still logged, not replaced by the disposal failure',
        );
        self::assertTrue(
            array_any($errors, static fn (array $r): bool => ($r['context']['message'] ?? null) === 'dispose callback failed'),
            'the disposal failure is logged separately',
        );
    }

    /**
     * No response has left the process yet at the point a successful
     * handler's own disposal fails; this may legitimately become the
     * ordinary generic 500, but must be logged exactly once (not twice,
     * once here and once by ExceptionHandlerMiddleware) and must not
     * leak any production detail about the disposal failure itself.
     */
    public function test_a_successful_handlers_disposal_failure_becomes_the_generic_500_logged_exactly_once(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $logger = new InMemoryLogger();
        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $router = new Router();
        $router->register(SucceedingControllerWithFailingDisposal::class);

        $kernel = new Kernel($app, $router);
        $response = $kernel->handle(new ServerRequest('GET', '/succeeds-with-failing-disposal'));

        self::assertSame(500, $response->getStatusCode(), 'no response has left the process yet, so a disposal failure legitimately becomes the ordinary generic 500');
        self::assertSame(['error' => 'Internal server error.'], json_decode((string) $response->getBody(), true), 'production must not leak any detail about the disposal failure');

        self::assertTrue(DisposalRecorder::$secondRan, 'a later dispose callback still ran despite an earlier one throwing');
        self::assertNotNull(DisposalRecorder::$scope);
        self::assertTrue(DisposalRecorder::$scope->isDisposed());

        $errors = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'error'));
        self::assertCount(1, $errors, 'the disposal failure must be logged exactly once');
        self::assertSame('dispose callback failed', $errors[0]['context']['message']);
    }

    /**
     * SafeLogger::log($this->app->get(LoggerInterface::class), ...) is
     * not actually safe on its own: PHP evaluates that get() call before
     * log() is ever entered, so a throwing LoggerInterface binding
     * escapes uncaught, right where disposeScope()'s own resolution
     * happens, replacing whatever it was trying to report on. This
     * proves it doesn't: ExceptionHandlerMiddleware's own construction-
     * time resolution succeeds (the fixture logger's first call), and
     * the later resolution disposeScope() makes throws instead; the
     * declared status must still survive that second failure.
     */
    public function test_a_declared_http_status_is_retained_even_when_the_logger_itself_cannot_be_resolved(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $app = new AppScope();
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $loggerFactory = new ThrowsAfterFirstResolutionLogger();
        $app->bind(LoggerInterface::class, $loggerFactory(...), shared: false);
        $app->boot();

        $router = new Router();
        $router->register(HttpStatusThrowingControllerWithFailingDisposal::class);

        $kernel = new Kernel($app, $router);
        $response = $kernel->handle(new ServerRequest('GET', '/http-status-throws-with-failing-disposal'));

        self::assertSame(400, $response->getStatusCode(), 'the declared status must survive even when the logger itself cannot be resolved');
        self::assertSame(['error' => 'declared client error'], json_decode((string) $response->getBody(), true));

        self::assertTrue(DisposalRecorder::$secondRan, 'disposal is still fully attempted regardless of whether reporting its failure is even possible');
    }
}
