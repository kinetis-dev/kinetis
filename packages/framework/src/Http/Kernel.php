<?php

declare(strict_types=1);

namespace Kinetis\Http;

use Kinetis\Cache\HttpCache;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Middleware\Exception\UnknownMiddlewareGroupException;
use Kinetis\Http\Middleware\GlobalMiddlewareDiscovery;
use Kinetis\Http\Middleware\GlobalMiddlewareOrder;
use Kinetis\Http\Routing\Exception\MethodNotAllowedException;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Http\Routing\Exception\RouteNotFoundException;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Routing\Route;
use Kinetis\Http\Routing\RouteMatch;
use Kinetis\Http\Routing\Router;
use Kinetis\Logging\SafeLogger;
use Kinetis\OpenApi\OpenApiDocumentProvider;
use Kinetis\Runtime\AppEnvironment;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\PathRequestInterface;
use Kinetis\Runtime\StreamableResponseInterface;
use Kinetis\Runtime\UnobservableClientConnection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionMethod;
use Throwable;
use WeakMap;

/**
 * The runtime-agnostic core every Kinetis\Runtime adapter drives. Consumes
 * and returns pure PSR-7; it never touches a superglobal, an environment
 * variable, or a runtime-specific function.
 *
 * Owns the per-request lifecycle: a fresh RequestScope is created before
 * routing/dispatch and disposed once the response is settled, before
 * `handle()` returns for an ordinary buffered response, and for a
 * StreamableResponseInterface on whichever settlement reaches its lease
 * first, see `deferDisposal()`.
 * `/openapi.json` and `/openapi` are ordinary routes on a discovered
 * controller ({@see \Kinetis\Http\OpenApi\DocumentationController}), not
 * something this class intercepts. Whether they are served is decided by
 * the composition root, which applies {@see \Kinetis\OpenApi\OpenApiAccess}
 * before constructing this class: a closed process hands it a Router
 * without those routes. The table is fixed for this Kernel's lifetime, so
 * a changed APP_ENV or OPENAPI_ENVIRONMENTS takes effect when the worker
 * restarts. What this class owns is the
 * {@see \Kinetis\OpenApi\OpenApiDocumentProvider} bound to its own Router,
 * which reaches that controller through the request scope.
 * Every request's RequestScope comes from AppScope::createRequestScope(),
 * so every initializer packages registered through
 * AppScope::onRequestScopeCreated() has run on it.
 *
 * `$collectsCyclesAfterRequest` (set from the driving
 * RuntimeAdapterInterface) gates the `gc_collect_cycles()` call that
 * follows every request-scope disposal, forcing cleanup of circular
 * references (including Fibers) between requests in a worker that runs
 * one request at a time. It is skipped under a boot-and-die SAPI, where
 * request shutdown releases the request's memory, uncollected cycles
 * included, before the script is re-entered, and under a runtime serving
 * requests concurrently, where a full collection would pause every
 * request in flight. A streamed
 * response's disposal happens after `handle()` has returned, so the flag
 * travels with its {@see StreamScopeLease}.
 *
 * The connection `handle()` is given for a request is bound into that
 * request's RequestScope as {@see ClientConnectionInterface}; the adapter
 * passes one per request. A caller that passes none, a test or a
 * hand-built Kernel, gets one that never reports a departure. The
 * request's method is bound there too, as {@see RequestMethod}.
 *
 * Every request runs through a global PSR-15 middleware pipeline, in the
 * order {@see GlobalMiddlewareOrder::resolve()} computes from `$app`'s
 * own `AppScope::middleware()` registrations and
 * `$discoveredGlobalMiddleware` (`#[AsGlobalMiddleware]` classes, sorted
 * by priority, minus anything already in `$app`'s explicit list),
 * terminating at `dispatchCore()`: routing and dispatch. A matched
 * route additionally runs its own `#[Middleware]` pipeline (class-level
 * then method-level) around `Dispatcher::dispatch()`, resolved from the
 * request's own RequestScope rather than `AppScope`. `#[AsOpenApiMiddleware]`
 * classes are published as the `openapi` middleware group, which
 * DocumentationController references like any other route middleware.
 *
 * `$httpCache` is the optional, production-only AOT cache (see
 * `Kinetis\Cache`), null by default. A route's binding plan is taken
 * from it, or, for a route it lacks or without it, derived from live
 * reflection; either way on the route's first request, then reused for
 * the Kernel's lifetime.
 *
 * Nothing about a request is kept on this class between calls, so
 * `handle()` may be entered again, from another Fiber, before an earlier
 * call returns or its streamed response is emitted.
 *
 * @phpstan-import-type HttpBindingPlan from Dispatcher
 */
final class Kernel
{
    private readonly OpenApiDocumentProvider $openApiDocuments;

    /**
     * The per-worker instances every request scope answers for, handed
     * to each scope as this one array; see dispatchCore().
     *
     * @var array<string, object>
     */
    private readonly array $workerInstances;

    /**
     * Telemetry::global(), held once: the per-process facade a swapped-in
     * backend reaches through. Whether it is enabled is still asked per
     * hook pair.
     */
    private readonly Telemetry $telemetry;

    /**
     * The one Dispatcher every request is dispatched through, each on its
     * own RequestScope passed as an argument; see Dispatcher::dispatchIn().
     * It holds only this Kernel's compiled hydration plans and Telemetry.
     */
    private readonly Dispatcher $dispatcher;

    /** @var array<string, list<class-string>> */
    private readonly array $groups;

    /** @var list<MiddlewareInterface> */
    private readonly array $globalMiddleware;

    /**
     * `dispatchCore()`, the global pipeline's terminal, as a closure
     * built once rather than per request.
     *
     * @var \Closure(ServerRequestInterface, ClientConnectionInterface): ResponseInterface
     */
    private readonly \Closure $core;

    /**
     * Each dispatched route's middleware references with its groups
     * expanded, built on the route's first request. Class-strings only,
     * derived from the route's own attributes and this Kernel's fixed
     * groups, so no request reaches it; keyed by the Route itself, so it
     * holds at most one entry per route and drops one with its route.
     *
     * @var WeakMap<Route, list<class-string>>
     */
    private readonly WeakMap $routeMiddleware;

    /**
     * Each dispatched route's binding plan, taken from the HttpCache or
     * derived on the route's first request. The plan reads only the
     * controller method's signature and the route's own placeholders,
     * so no request reaches it; keyed by the Route itself, like
     * `$routeMiddleware`, because two routes to one method can bind
     * different path parameters.
     *
     * @var WeakMap<Route, list<HttpBindingPlan>>
     */
    private readonly WeakMap $bindingPlans;

    public function __construct(
        private readonly AppScope $app,
        private readonly Router $router,
        private readonly bool $collectsCyclesAfterRequest = false,
        private readonly ?HttpCache $httpCache = null,
        /** @var list<class-string> */
        private readonly array $discoveredGlobalMiddleware = [],
        /** @var list<class-string> */
        private readonly array $discoveredOpenApiMiddleware = [],
        /** @var array<string, list<class-string>> #[AsMiddlewareGroup]-declared groups, each already priority-sorted; see GlobalMiddlewareDiscovery::discoverAll()'s `groups` bucket. */
        private readonly array $middlewareGroups = [],
    ) {
        // The built-in `openapi` group: what discovery found, plus this
        // application's own AppScope::openApiMiddleware() registrations,
        // which discovery cannot see. Always defined even when empty:
        // DocumentationController references it unconditionally.
        $this->groups = [
            ...$this->middlewareGroups,
            GlobalMiddlewareDiscovery::OPENAPI_GROUP => GlobalMiddlewareOrder::merge(
                $app->openApiMiddlewares(),
                $this->discoveredOpenApiMiddleware,
            ),
        ];

        $this->assertMiddlewareGroupsExist();
        $this->routeMiddleware = new WeakMap();
        $this->bindingPlans = new WeakMap();

        // Resolved from AppScope, not RequestScope: global middleware
        // wraps the entire request, including before any RequestScope
        // exists.
        $order = GlobalMiddlewareOrder::resolve($this->app->middlewares(), $this->discoveredGlobalMiddleware);

        // Built here, from this Kernel's own Router, so the document can
        // only ever describe the route table this process dispatches
        // against; a deployment brings a new Kernel and with it a new
        // provider, which is the whole invalidation story. A scope that
        // was never booted has no AppEnvironment to consult; Production
        // is the side AppEnvironment itself lands an unrecognized name on.
        //
        // The global order and the group map are the ones this Kernel
        // dispatches against, as class-strings: what protects a route is
        // read from the classes, never from an instance, so describing
        // the document constructs no middleware.
        $this->openApiDocuments = new OpenApiDocumentProvider(
            $this->router,
            $app->has(AppEnvironment::class) && ($environment = $app->get(AppEnvironment::class)) instanceof AppEnvironment
                ? $environment
                : AppEnvironment::Production,
            $order,
            $this->groups,
        );

        /** @var list<MiddlewareInterface> $globalMiddleware */
        $globalMiddleware = array_map($this->app->get(...), $order);
        $this->globalMiddleware = $globalMiddleware;
        $this->core = $this->dispatchCore(...);
        $this->telemetry = Telemetry::global();
        // Built with AppScope only because the constructor requires a
        // container: dispatchIn() resolves from the scope it is given.
        $this->dispatcher = new Dispatcher($this->app, hydrationPlans: $this->httpCache->hydrationPlans ?? []);
        $this->workerInstances = [
            Router::class => $this->router,
            OpenApiDocumentProvider::class => $this->openApiDocuments,
        ];
    }

    /**
     * Handles one request. $connection answers whether this request's
     * client has left; the adapter serving the request passes its own.
     */
    public function handle(
        ServerRequestInterface $request,
        ClientConnectionInterface $connection = new UnobservableClientConnection(),
    ): ResponseInterface {
        // Around the whole global pipeline, so the request's telemetry
        // encloses the fixed global middleware too. The facade contains a
        // backend failure, so neither call can change the outcome.
        $telemetry = $this->telemetry;
        $traced = $telemetry->enabled();
        $requestToken = $traced ? $telemetry->requestStarted($request) : null;

        // The middleware list and the core are this Kernel's; only the
        // pipeline object, which carries this request's own connection,
        // is per request, so nothing about one request is held where
        // another can reach it.
        $pipeline = new GlobalPipeline($this->globalMiddleware, $this->core, $connection, $telemetry);

        try {
            $response = $pipeline->handle($request);
        } catch (Throwable $e) {
            if ($traced) {
                $telemetry->requestEnded($requestToken, $e);
            }

            throw $e;
        }

        // Outside the pipeline, so every middleware saw the response GET
        // would get, error responses included.
        if ($request->getMethod() === 'HEAD') {
            $response = self::withoutBody($response);
        }

        if ($traced) {
            $telemetry->requestEnded($requestToken, $response);
        }

        return $response;
    }

    /**
     * The answer to HEAD: $response's status and headers without its
     * body (RFC 9110 §9.3.2), whichever route produced it.
     *
     * A stream is abandoned, so its emitter never runs on any adapter,
     * and replaced by one that writes nothing: an adapter still frames
     * it as the stream GET would get, rather than declaring a
     * `Content-Length: 0` GET would not send. A buffered response whose
     * status admits content declares the length of the body it drops,
     * unless its handler declared one.
     */
    private static function withoutBody(ResponseInterface $response): ResponseInterface
    {
        if ($response instanceof StreamableResponseInterface) {
            $response->abandon();

            return new StreamedResponse($response, static function (): void {});
        }

        $status = $response->getStatusCode();

        if ($status >= 200 && $status !== 204 && $status !== 304 && !$response->hasHeader('Content-Length')) {
            $body = $response instanceof BufferedResponse ? $response->contents() : (string) $response->getBody();
            $response = $response->withHeader('Content-Length', (string) \strlen($body));
        }

        return $response->withBody(new StringStream(''));
    }

    /**
     * Every `@name` group reference across every registered route is
     * checked once here, at construction, rather than when a request
     * happens to hit the route carrying it: a typo'd group name stops
     * the worker from starting instead of turning into a 500 for whoever
     * hits that one endpoint first.
     */
    private function assertMiddlewareGroupsExist(): void
    {
        foreach ($this->router->routes() as $route) {
            foreach ($route->middleware as $reference) {
                if (!str_starts_with($reference, Middleware::GROUP_PREFIX)) {
                    continue;
                }

                $group = substr($reference, strlen(Middleware::GROUP_PREFIX));

                if (!isset($this->groups[$group])) {
                    throw UnknownMiddlewareGroupException::forRoute(
                        $group,
                        $route->controllerClass,
                        $route->controllerMethod,
                        array_keys($this->groups),
                    );
                }
            }
        }
    }

    private function dispatchCore(ServerRequestInterface $request, ClientConnectionInterface $connection): ResponseInterface
    {
        $scope = $this->app->createRequestScope();

        // Kinetis\Http\OpenApi\DocumentationController is discovered and
        // dispatched like any other controller, so what it needs has to
        // be resolvable, and neither can come from AppScope: the Router
        // is built after boot() has locked it, and the document provider
        // is tied to that same Router. Providing them here keeps every
        // entry point unchanged; both are this Kernel's, so every scope
        // is handed the same array.
        $scope->provide($this->workerInstances);
        // Per request rather than in AppScope: the answer is about the
        // request in flight, so an app-scoped service must not hold it.
        $scope->instance(ClientConnectionInterface::class, $connection);
        $scope->instance(RequestMethod::class, new RequestMethod($request->getMethod()));

        try {
            $response = $this->matchAndDispatch($scope, $request);
        } catch (Throwable $e) {
            // A route/controller failure is already the outcome; see
            // disposeScope()'s own docblock for why a cleanup failure
            // must never replace it.
            $this->disposeScope($scope, $request, $e);

            throw $e;
        }

        // A streamed response's body has not been written yet, and the
        // code that writes it runs on this scope.
        if ($response instanceof StreamableResponseInterface) {
            return $this->deferDisposal($scope, $request, $response);
        }

        // The handler succeeded, but $response has not left this process
        // yet; disposeScope() may still legitimately turn this into the
        // generic 500 every other uncaught exception produces, see its
        // own docblock.
        $this->disposeScope($scope, $request, null);

        return $response;
    }

    /**
     * Keeps $scope alive past dispatch, and returns a StreamedResponse
     * that releases it when its body is emitted or the response is
     * settled without one.
     *
     * A streamed body is written after `handle()` has returned, by an
     * adapter, against code that resolves from this request's own
     * container, so disposing before returning would tear the scope out
     * from under the emitter. Ownership of the release sits in one
     * {@see StreamScopeLease}, which the wrapper holds and every `with*`
     * clone of it carries, so a header or status edit after dispatch
     * hands on a response that still owns the scope. A wrapper nothing
     * settles is released when its last reference is dropped, see
     * {@see StreamScopeLease}.
     *
     * Status, headers, protocol version and reason phrase all come from
     * $response, which the wrapper composes unchanged.
     */
    private function deferDisposal(
        RequestScope $scope,
        ServerRequestInterface $request,
        ResponseInterface&StreamableResponseInterface $response,
    ): ResponseInterface {
        $lease = new StreamScopeLease(
            $this->app,
            $scope,
            $request->getMethod(),
            self::path($request),
            $this->collectsCyclesAfterRequest,
        );

        return new StreamedResponse($response, $response->getEmitter(), $lease);
    }

    private function matchAndDispatch(RequestScope $scope, ServerRequestInterface $request): ResponseInterface
    {
        try {
            $telemetry = $this->telemetry;
            $method = $request->getMethod();
            $path = self::path($request);

            if ($telemetry->enabled()) {
                $matchToken = $telemetry->routeMatchStarted($method, $path);

                try {
                    $match = $this->router->match($method, $path);
                    $telemetry->routeMatchEnded($matchToken, $match->route->pathTemplate);
                } catch (Throwable $e) {
                    $telemetry->routeMatchEnded($matchToken, null);

                    throw $e;
                }
            } else {
                $match = $this->router->match($method, $path);
            }

            // Resolved from $scope, not $this->app: unlike the global
            // pipeline's middleware, route-level #[Middleware] is exactly
            // the kind likely to need a per-request dependency (a resolved
            // "current user", TransactionGuard, ...), so it gets the same
            // fresh-per-request container a controller would.
            $routeMiddlewareClasses = $this->routeMiddleware[$match->route]
                ??= Middleware::expandGroups($match->route->middleware, $this->groups);

            // An empty pipeline would only call its core.
            if ($routeMiddlewareClasses === []) {
                return $this->dispatch($scope, $match, $request);
            }

            // A loop rather than array_map($scope->get(...)): no closure
            // and no callable check per request.
            $routeMiddleware = [];

            foreach ($routeMiddlewareClasses as $class) {
                /** @var MiddlewareInterface $middleware the scope builds the middleware class the route names */
                $middleware = $scope->get($class);
                $routeMiddleware[] = $middleware;
            }

            $routePipeline = new MiddlewarePipeline(
                $routeMiddleware,
                new CallableRequestHandler(
                    fn (ServerRequestInterface $request): ResponseInterface => $this->dispatch($scope, $match, $request),
                ),
            );

            return $routePipeline->handle($request);
        } catch (RouteNotFoundException $e) {
            return $this->error(404, $e->getMessage());
        } catch (MethodNotAllowedException $e) {
            return $this->error(405, $e->getMessage(), ['Allow' => implode(', ', $e->allowedMethods)]);
        }
    }

    /**
     * $request's URI path, read from the runtime's parsed request when it
     * holds one, see {@see PathRequestInterface}.
     */
    private static function path(ServerRequestInterface $request): string
    {
        return $request instanceof PathRequestInterface ? $request->uriPath() : $request->getUri()->getPath();
    }

    /**
     * Dispatches $match on $scope with the route's binding plan, looked
     * up or derived on its first request and reused, see `$bindingPlans`,
     * through this Kernel's one Dispatcher.
     */
    private function dispatch(RequestScope $scope, RouteMatch $match, ServerRequestInterface $request): ResponseInterface
    {
        $route = $match->route;
        $plan = $this->bindingPlans[$route] ??= $this->httpCache?->httpBindingPlans["{$route->controllerClass}::{$route->controllerMethod}"]
            ?? Dispatcher::derivePlan(new ReflectionMethod($route->controllerClass, $route->controllerMethod), $route);

        return $this->dispatcher->dispatchIn($scope, $plan, $match, $request);
    }

    /**
     * Disposes $scope without letting a cleanup failure silently replace
     * or suppress the real outcome dispatchCore() already has in hand.
     * A successful streamed response never reaches here; its scope
     * outlives dispatch, see deferDisposal().
     *
     * $primaryFailure is the route/controller Throwable already
     * propagating, or null on the success path. PHP's own `finally`
     * semantics would otherwise let a Throwable raised while disposing
     * silently replace whichever one is currently in flight, exactly
     * the defect this method exists to close: a declared
     * HttpStatusExceptionInterface's real status, or a generic failure's
     * real diagnostic, must never become a misleading "cleanup failed"
     * 500 instead.
     *
     * - $primaryFailure !== null: dispose()'s own failure is logged here,
     *   separately, through AppScope's own LoggerInterface ($scope is
     *   already disposed by the time SafeLogger's own catch could run,
     *   so it can no longer resolve one safely), and then discarded.
     *   $primaryFailure itself is left completely untouched for the
     *   caller to rethrow.
     * - $primaryFailure === null: nothing has gone out to the client yet,
     *   so it's safe (and correct, since something in cleanup is
     *   genuinely broken) to let dispose()'s own failure propagate
     *   normally: it reaches ExceptionHandlerMiddleware exactly like
     *   any other uncaught exception, logged exactly once there, never
     *   here too.
     */
    private function disposeScope(RequestScope $scope, ServerRequestInterface $request, ?Throwable $primaryFailure): void
    {
        try {
            try {
                $scope->dispose();
            } catch (Throwable $disposeFailure) {
                if ($primaryFailure === null) {
                    throw $disposeFailure;
                }

                // logFrom(), not log(): SafeLogger::log($this->app->get(...), ...)
                // would evaluate that get() call before log() is ever
                // entered, so a throwing LoggerInterface binding/factory
                // would escape uncaught right here and replace
                // $primaryFailure anyway, exactly the defect this method
                // exists to close, just moved one level up. Passing the
                // resolution itself as a callable keeps it inside the
                // same containment as the logger's own log() call.
                SafeLogger::logFrom(
                    function (): LoggerInterface {
                        /** @var LoggerInterface */
                        return $this->app->get(LoggerInterface::class);
                    },
                    LogLevel::ERROR,
                    'Request scope disposal failed while handling {method} {path}, after {originalClass} was already the outcome: {message}',
                    [
                        'method' => $request->getMethod(),
                        'path' => self::path($request),
                        'originalClass' => $primaryFailure::class,
                        'message' => $disposeFailure->getMessage(),
                        'exception' => $disposeFailure,
                    ],
                );
            }
        } finally {
            if ($this->collectsCyclesAfterRequest) {
                gc_collect_cycles();
            }
        }
    }




    /**
     * @param array<string, string> $headers
     */
    private function error(int $status, string $message, array $headers = []): ResponseInterface
    {
        return ErrorResponse::create($status, $message, $headers);
    }


}
