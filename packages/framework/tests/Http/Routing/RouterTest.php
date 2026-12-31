<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Routing;

use Kinetis\Cache\Exception\CacheArtifactExceptionInterface;
use Kinetis\Http\Routing\Exception\ConflictingRegistrationContextException;
use Kinetis\Http\Routing\Exception\DuplicateRouteException;
use Kinetis\Http\Routing\Exception\MethodNotAllowedException;
use Kinetis\Http\Routing\Exception\RouteNotFoundException;
use Kinetis\Http\Routing\Route;
use Kinetis\Http\Routing\RouteMatch;
use Kinetis\Http\Routing\Router;
use Kinetis\Tests\Http\Fixtures\AtomicConstraintFailureController;
use Kinetis\Tests\Http\Fixtures\AtomicRegistrationFailureController;
use Kinetis\Tests\Http\Fixtures\ConstrainedRouteController;
use Kinetis\Tests\Http\Fixtures\ClassLevelMiddleware;
use Kinetis\Tests\Http\Fixtures\DuplicateRouteControllerA;
use Kinetis\Tests\Http\Fixtures\DuplicateRouteControllerB;
use Kinetis\Tests\Http\Fixtures\MethodLevelMiddleware;
use Kinetis\Tests\Http\Fixtures\MiddlewareTestController;
use Kinetis\Tests\Http\Fixtures\MixedAndExactSegmentController;
use Kinetis\Tests\Http\Fixtures\MultiVerbController;
use Kinetis\Tests\Http\Fixtures\PlaceholderBeforeStaticController;
use Kinetis\Tests\Http\Fixtures\PrefixPlaceholderConstraintController;
use Kinetis\Tests\Http\Fixtures\SameShapeConstraintConflictController;
use Kinetis\Tests\Http\Fixtures\SameControllerConflictController;
use Kinetis\Tests\Http\Fixtures\UserController;
use Kinetis\Reflection\Exception\AttributeScopeException;
use Kinetis\Tests\Http\Fixtures\PrefixedOrderController;
use Kinetis\Tests\Http\Fixtures\PrefixedUserController;
use Kinetis\Tests\Reflection\Fixtures\AbstractRouted;
use Kinetis\Tests\Reflection\Fixtures\InheritsHelperOnly;
use Kinetis\Tests\Reflection\Fixtures\InheritsRoute;
use Kinetis\Tests\Reflection\Fixtures\UsesRoutedTrait;
use Kinetis\Http\Routing\Exception\InvalidRoutePathException;
use Kinetis\Tests\Http\Fixtures\AdminScopedMiddleware;
use Kinetis\Tests\Http\Fixtures\EmptyPathController;
use Kinetis\Tests\Http\Fixtures\GroupReferencingController;
use Kinetis\Tests\Http\Fixtures\HeadRoutingController;
use Kinetis\Tests\Http\Fixtures\MultiLayerPrefixController;
use Kinetis\Tests\Http\Fixtures\UnrootedMiddlewarePrefixController;
use Kinetis\Tests\Http\Fixtures\UnrootedPathController;
use Kinetis\Tests\Http\Fixtures\UnrootedPrefixController;
use Kinetis\Tests\Http\Fixtures\VersionedMiddleware;
use Kinetis\Tests\Http\Fixtures\VersionPrefixedController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function test_matches_a_static_route(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $match = $router->match('GET', '/users');

        self::assertSame('index', $match->route->controllerMethod);
        self::assertSame([], $match->pathParams);
    }

    public function test_matches_a_route_with_path_parameters(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $match = $router->match('GET', '/users/42');

        self::assertSame('show', $match->route->controllerMethod);
        self::assertSame(['id' => '42'], $match->pathParams);
    }

    /**
     * A request path with surplus slashes matches a placeholder route as
     * its canonical form does, the path normalized once for every route
     * tried.
     */
    public function test_a_path_with_surplus_slashes_matches_a_placeholder_route(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        foreach (['/users/42/', '//users/42', '/users/42//'] as $path) {
            $match = $router->match('GET', $path);

            self::assertSame('show', $match->route->controllerMethod, $path);
            self::assertSame(['id' => '42'], $match->pathParams, $path);
        }

        $this->expectException(MethodNotAllowedException::class);
        $router->match('DELETE', '/users/42/');
    }

    /**
     * A static route answers its template and every path normalising to
     * it with the one match it keeps; a method it lacks is a 405 and an
     * unknown path a 404 whether or not the path is already normal.
     */
    public function test_a_static_route_answers_its_path_in_any_form_and_misses_alike(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $match = $router->match('GET', '/users');

        foreach (['/users/', '//users', 'users', '/users//'] as $path) {
            self::assertSame($match, $router->match('GET', $path), $path);
        }

        foreach (['/users', '/users/'] as $path) {
            try {
                $router->match('DELETE', $path);
                self::fail("Expected a MethodNotAllowedException for {$path}.");
            } catch (MethodNotAllowedException $e) {
                self::assertSame(['GET', 'HEAD', 'POST'], $e->allowedMethods, $path);
            }
        }

        foreach (['/nothing', '/nothing/', ''] as $path) {
            try {
                $router->match('GET', $path);
                self::fail("Expected a RouteNotFoundException for {$path}.");
            } catch (RouteNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_applies_the_configured_status_code(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $match = $router->match('POST', '/users');

        self::assertSame(201, $match->route->status);
    }

    public function test_unknown_path_throws_route_not_found(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/does-not-exist');
    }

    public function test_known_path_with_wrong_method_throws_method_not_allowed(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $this->expectException(MethodNotAllowedException::class);
        $router->match('DELETE', '/users');
    }

    public function test_method_not_allowed_exposes_the_real_allowed_methods_list(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        try {
            $router->match('DELETE', '/users');
            self::fail('Expected a MethodNotAllowedException.');
        } catch (MethodNotAllowedException $e) {
            // Deterministic and deduplicated regardless of registration
            // order; Route::compareForMatching()'s own content-based
            // tiebreak (httpMethod alphabetically, once every path
            // segment ties) is what actually produces this order now,
            // not whichever method UserController happened to declare
            // first.
            self::assertSame(['GET', 'HEAD', 'POST'], $e->allowedMethods);
        }
    }

    public function test_a_head_request_falls_back_to_the_get_route(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(HeadRoutingController::class);

        self::assertSame($router->match('GET', '/users'), $router->match('HEAD', '/users'));
        self::assertSame($router->match('GET', '/users'), $router->match('HEAD', '/users/'));

        $match = $router->match('HEAD', '/users/42');
        self::assertSame('show', $match->route->controllerMethod);
        self::assertSame('GET', $match->route->httpMethod);
        self::assertSame(['id' => '42'], $match->pathParams);

        // A static POST route on the path does not hide the placeholder
        // GET route that answers GET for it.
        self::assertSame('item', $router->match('HEAD', '/items/new')->route->controllerMethod);
    }

    public function test_an_explicit_head_route_wins_over_the_get_route(): void
    {
        $router = new Router();
        $router->register(HeadRoutingController::class);

        self::assertSame('docsHead', $router->match('HEAD', '/docs')->route->controllerMethod);
        self::assertSame('docs', $router->match('GET', '/docs')->route->controllerMethod);

        // Matching order ranks GET ahead of HEAD on the same template.
        $routes = array_values(array_filter(
            $router->routes(),
            static fn (Route $route): bool => $route->pathTemplate === '/files/{name}',
        ));
        self::assertSame(['GET', 'HEAD'], array_map(static fn (Route $route): string => $route->httpMethod, $routes));

        $match = $router->match('HEAD', '/files/a.txt');
        self::assertSame('fileHead', $match->route->controllerMethod);
        self::assertSame(['name' => 'a.txt'], $match->pathParams);
        self::assertSame('file', $router->match('GET', '/files/a.txt')->route->controllerMethod);

        $reconstructed = Router::fromArray($router->toArray());
        self::assertSame('docsHead', $reconstructed->match('HEAD', '/docs')->route->controllerMethod);
        self::assertSame('fileHead', $reconstructed->match('HEAD', '/files/a.txt')->route->controllerMethod);
        self::assertSame('item', $reconstructed->match('HEAD', '/items/7')->route->controllerMethod);
    }

    public function test_a_head_request_without_a_get_route_is_method_not_allowed(): void
    {
        $router = new Router();
        $router->register(HeadRoutingController::class);

        try {
            $router->match('HEAD', '/submit');
            self::fail('Expected a MethodNotAllowedException.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['POST'], $e->allowedMethods);
        }
    }

    public function test_the_allow_list_names_head_once_wherever_get_is_allowed(): void
    {
        $router = new Router();
        $router->register(HeadRoutingController::class);

        foreach (['/docs' => ['GET', 'HEAD'], '/files/a' => ['GET', 'HEAD'], '/items/new' => ['POST', 'GET', 'HEAD']] as $path => $allowed) {
            try {
                $router->match('DELETE', $path);
                self::fail("Expected a MethodNotAllowedException for {$path}.");
            } catch (MethodNotAllowedException $e) {
                self::assertSame($allowed, $e->allowedMethods, $path);
            }
        }
    }

    public function test_to_array_from_array_round_trip_behaves_identically_to_live_registration(): void
    {
        $live = new Router();
        $live->register(UserController::class);

        $reconstructed = Router::fromArray($live->toArray());

        $liveMatch = $live->match('GET', '/users/42');
        $reconstructedMatch = $reconstructed->match('GET', '/users/42');

        self::assertSame($liveMatch->route->controllerMethod, $reconstructedMatch->route->controllerMethod);
        self::assertSame($liveMatch->pathParams, $reconstructedMatch->pathParams);
        self::assertSame($liveMatch->route->status, $reconstructedMatch->route->status);
    }

    public function test_to_array_from_array_round_trip_preserves_route_not_found_behavior(): void
    {
        $reconstructed = Router::fromArray((new Router())->toArray());

        $this->expectException(RouteNotFoundException::class);
        $reconstructed->match('GET', '/does-not-exist');
    }

    public function test_a_route_with_no_middleware_attributes_has_an_empty_middleware_list(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        $match = $router->match('GET', '/users');

        self::assertSame([], $match->route->middleware);
    }

    public function test_class_and_method_level_middleware_are_combined_class_first(): void
    {
        $router = new Router();
        $router->register(MiddlewareTestController::class);

        $match = $router->match('GET', '/middleware-test');

        self::assertSame(
            [ClassLevelMiddleware::class, MethodLevelMiddleware::class],
            $match->route->middleware,
        );
    }

    public function test_to_array_from_array_round_trip_preserves_middleware(): void
    {
        $live = new Router();
        $live->register(MiddlewareTestController::class);

        $reconstructed = Router::fromArray($live->toArray());

        $liveMatch = $live->match('GET', '/middleware-test');
        $reconstructedMatch = $reconstructed->match('GET', '/middleware-test');

        self::assertSame($liveMatch->route->middleware, $reconstructedMatch->route->middleware);
        self::assertSame(
            [ClassLevelMiddleware::class, MethodLevelMiddleware::class],
            $reconstructedMatch->route->middleware,
        );
    }

    public function test_registering_a_route_claiming_the_same_requests_throws(): void
    {
        $router = new Router();
        $router->register(DuplicateRouteControllerA::class);

        // A different placeholder name doesn't change which paths match:
        // /dup/{key} claims exactly the requests /dup/{id} already owns.
        $this->expectException(DuplicateRouteException::class);

        $router->register(DuplicateRouteControllerB::class);
    }

    public function test_a_controller_with_an_early_valid_and_later_invalid_route_registers_none_of_its_routes(): void
    {
        $router = new Router();

        try {
            $router->register(AtomicRegistrationFailureController::class);
            self::fail('Expected an InvalidRoutePathException.');
        } catch (InvalidRoutePathException) {
            // Expected: the whole point of this test.
        }

        self::assertSame([], $router->routes());
        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/atomic-fail/valid');
    }

    public function test_retrying_a_still_invalid_controller_fails_again_rather_than_becoming_a_no_op(): void
    {
        $router = new Router();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $router->register(AtomicRegistrationFailureController::class);
                self::fail("Expected an InvalidRoutePathException on attempt {$attempt}.");
            } catch (InvalidRoutePathException) {
                // A failed attempt must never be marked registered; retried
                // here to prove the second attempt fails identically rather
                // than silently no-opping the way a successful class would.
            }
        }

        self::assertSame([], $router->routes());
    }

    public function test_registering_the_same_class_twice_is_a_safe_no_op(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(UserController::class);

        // UserController declares 7 routes; a second registration must not
        // duplicate any of them.
        self::assertCount(7, $router->routes());
    }

    public function test_a_method_carrying_two_different_verb_attributes_registers_both_independently(): void
    {
        $router = new Router();
        $router->register(MultiVerbController::class);

        self::assertCount(2, $router->routes());
        self::assertSame('handle', $router->match('GET', '/multi')->route->controllerMethod);
        self::assertSame('handle', $router->match('POST', '/multi')->route->controllerMethod);
    }

    public function test_two_methods_on_one_controller_claiming_the_same_request_conflict(): void
    {
        $router = new Router();

        $this->expectException(DuplicateRouteException::class);
        $router->register(SameControllerConflictController::class);
    }

    public function test_a_same_controller_conflict_registers_none_of_its_routes(): void
    {
        $router = new Router();

        try {
            $router->register(SameControllerConflictController::class);
            self::fail('Expected a DuplicateRouteException.');
        } catch (DuplicateRouteException) {
            // Expected: the whole point of this test.
        }

        self::assertSame([], $router->routes());
    }

    public function test_route_precedence_is_independent_of_declaration_order(): void
    {
        $router = new Router();
        // byId() (the unconstrained placeholder) is declared, and therefore
        // reflected, before self() (the static segment); a router matching
        // in registration/reflection order would resolve "/scoped/self" to
        // byId() instead.
        $router->register(PlaceholderBeforeStaticController::class);

        self::assertSame('self', $router->match('GET', '/scoped/self')->route->controllerMethod);
        self::assertSame('byId', $router->match('GET', '/scoped/anything-else')->route->controllerMethod);
    }

    public function test_to_array_from_array_round_trip_preserves_match_order(): void
    {
        $live = new Router();
        $live->register(PlaceholderBeforeStaticController::class);

        $reconstructed = Router::fromArray($live->toArray());

        self::assertSame(
            array_map(fn ($r) => $r->pathTemplate, $live->routes()),
            array_map(fn ($r) => $r->pathTemplate, $reconstructed->routes()),
        );
        self::assertSame('self', $reconstructed->match('GET', '/scoped/self')->route->controllerMethod);
    }

    public function test_a_fully_literal_segment_beats_a_mixed_segment_regardless_of_declaration_order(): void
    {
        $router = new Router();
        // template() (the mixed "report-{id}.pdf" route) is declared,
        // and therefore reflected, before exact() (the fully literal
        // "report-2026.pdf" route), proving the exact route still wins
        // for the path it also matches.
        $router->register(MixedAndExactSegmentController::class);

        self::assertSame('exact', $router->match('GET', '/files/report-2026.pdf')->route->controllerMethod);
        self::assertSame('template', $router->match('GET', '/files/report-abc.pdf')->route->controllerMethod);
    }

    public function test_to_array_from_array_round_trip_preserves_mixed_segment_precedence(): void
    {
        $live = new Router();
        $live->register(MixedAndExactSegmentController::class);

        $reconstructed = Router::fromArray($live->toArray());

        self::assertSame(
            'exact',
            $reconstructed->match('GET', '/files/report-2026.pdf')->route->controllerMethod,
        );
    }

    public function test_registering_the_same_class_twice_with_the_same_global_middleware_stays_idempotent(): void
    {
        $router = new Router();
        $router->register(UserController::class, [VersionedMiddleware::class]);
        $router->register(UserController::class, [VersionedMiddleware::class]);

        self::assertCount(7, $router->routes());
        self::assertSame('index', $router->match('GET', '/v1/users')->route->controllerMethod);
    }

    public function test_registering_the_same_class_with_a_different_global_middleware_context_throws(): void
    {
        $router = new Router();
        $router->register(UserController::class, [VersionedMiddleware::class]);

        $this->expectException(ConflictingRegistrationContextException::class);
        $router->register(UserController::class, []);
    }

    public function test_a_conflicting_second_registration_leaves_the_first_contexts_routes_untouched(): void
    {
        $router = new Router();
        $router->register(UserController::class, [VersionedMiddleware::class]);

        try {
            $router->register(UserController::class, []);
            self::fail('Expected a ConflictingRegistrationContextException.');
        } catch (ConflictingRegistrationContextException) {
            // Expected: the routes committed under the first, real
            // context must remain exactly as they were.
        }

        self::assertSame('index', $router->match('GET', '/v1/users')->route->controllerMethod);
        self::assertCount(7, $router->routes());
    }

    public function test_registering_a_class_reconstructed_from_a_compiled_artifact_always_throws(): void
    {
        $live = new Router();
        $live->register(UserController::class);

        $reconstructed = Router::fromArray($live->toArray());

        // The compiled artifact carries no record of the original
        // $globalMiddleware context, so a later live register() call
        // for the same class can never be verified as compatible with
        // it, so it is rejected rather than trusted.
        $this->expectException(ConflictingRegistrationContextException::class);
        $reconstructed->register(UserController::class);
    }

    public function test_a_routed_method_inherited_from_a_parent_is_rejected(): void
    {
        $router = new Router();

        // The #[Get] belongs to the parent while #[Hidden], #[Middleware]
        // and everything else on the child would go unread; registering
        // it would honour one class's attributes and ignore the other's.
        $this->expectException(AttributeScopeException::class);
        $this->expectExceptionMessage(AbstractRouted::class);

        $router->register(InheritsRoute::class);
    }

    public function test_inheriting_a_plain_helper_alongside_an_own_route_stays_legal(): void
    {
        $router = new Router();
        $router->register(InheritsHelperOnly::class);

        // Only an inherited *routed* method is an error; a controller may
        // still extend a base class for ordinary shared behaviour.
        self::assertSame(['/own'], array_map(fn ($r) => $r->pathTemplate, $router->routes()));
    }

    public function test_a_routed_method_used_from_a_trait_registers(): void
    {
        $router = new Router();
        $router->register(UsesRoutedTrait::class);

        self::assertSame(['/from-trait'], array_map(fn ($r) => $r->pathTemplate, $router->routes()));
    }

    public function test_an_abstract_controller_cannot_be_registered(): void
    {
        $router = new Router();

        $this->expectException(AttributeScopeException::class);
        $this->expectExceptionMessage('is abstract and cannot be registered');

        $router->register(AbstractRouted::class);
    }

    public function test_a_route_prefix_is_prepended_to_every_route_on_the_controller(): void
    {
        $router = new Router();
        $router->register(PrefixedUserController::class);

        // Canonicalized, not order-dependent: routes() is now sorted by
        // Route::compareForMatching() (a deeper path sorts ahead of a
        // shallower one that could never actually compete with it for
        // the same request), not registration order; this test only
        // cares that both paths were correctly prefixed.
        self::assertEqualsCanonicalizing(
            ['/users', '/users/{id}'],
            array_map(fn ($r) => $r->pathTemplate, $router->routes()),
        );
    }

    public function test_a_route_prefix_normalises_stray_slashes(): void
    {
        $router = new Router();
        $router->register(PrefixedOrderController::class);

        // Declared as '/orders/'; the trailing slash is normalised away.
        // A missing *leading* slash is rejected instead; see
        // test_a_route_prefix_must_start_with_a_slash. Canonicalized, not
        // order-dependent; see the identical note above.
        self::assertEqualsCanonicalizing(
            ['/orders', '/orders/{id}'],
            array_map(fn ($r) => $r->pathTemplate, $router->routes()),
        );
    }

    public function test_two_controllers_sharing_a_trait_under_different_prefixes_do_not_conflict(): void
    {
        $router = new Router();
        $router->register(PrefixedUserController::class);

        // Identical route attributes, different prefixes: conflict
        // detection sees the resolved paths, so these are distinct.
        $router->register(PrefixedOrderController::class);

        self::assertSame('show', $router->match('GET', '/users/7')->route->controllerMethod);
        self::assertSame(
            PrefixedOrderController::class,
            $router->match('GET', '/orders/7')->route->controllerClass,
        );
    }

    public function test_a_route_path_must_start_with_a_slash(): void
    {
        $router = new Router();

        $this->expectException(InvalidRoutePathException::class);
        $this->expectExceptionMessage('declares the path "users"; a route path must start with "/"');

        $router->register(UnrootedPathController::class);
    }

    public function test_an_empty_route_path_is_rejected_rather_than_claiming_the_root(): void
    {
        $router = new Router();

        // '' would normalise to '/', so a likely typo would quietly take
        // over the root route.
        $this->expectException(InvalidRoutePathException::class);

        $router->register(EmptyPathController::class);
    }

    public function test_a_route_prefix_must_start_with_a_slash(): void
    {
        $router = new Router();

        $this->expectException(InvalidRoutePathException::class);
        $this->expectExceptionMessage('#[RoutePrefix("users")]');

        $router->register(UnrootedPrefixController::class);
    }

    public function test_a_route_declaring_a_slash_sits_at_its_prefix(): void
    {
        $router = new Router();
        $router->register(PrefixedUserController::class);

        self::assertSame('index', $router->match('GET', '/users')->route->controllerMethod);
    }

    public function test_a_middlewares_own_route_prefix_is_prepended_to_a_referencing_controllers_routes(): void
    {
        $router = new Router();
        $router->register(VersionPrefixedController::class);

        self::assertSame('index', $router->match('GET', '/v1/users')->route->controllerMethod);
    }

    public function test_a_global_middlewares_prefix_is_outermost(): void
    {
        $router = new Router();
        $router->register(UserController::class, [VersionedMiddleware::class]);

        self::assertSame('index', $router->match('GET', '/v1/users')->route->controllerMethod);
    }

    public function test_every_prefix_layer_composes_outer_to_inner(): void
    {
        $router = new Router();

        // Global (VersionedMiddleware, "/v1") -> route-level class-level
        // middleware (also VersionedMiddleware here, "/v1" again, proving
        // the same class can legitimately contribute at two different
        // layers without collapsing) -> route-level method-level
        // middleware (AdminScopedMiddleware, "/admin") -> the controller's
        // own #[RoutePrefix] ("/users") -> the route's own declared path.
        $router->register(MultiLayerPrefixController::class, [VersionedMiddleware::class]);

        self::assertSame(
            ['/v1/v1/admin/users/{id}'],
            array_map(fn ($r) => $r->pathTemplate, $router->routes()),
        );
        self::assertSame(['id' => '42'], $router->match('GET', '/v1/v1/admin/users/42')->pathParams);
    }

    public function test_a_middleware_group_reference_never_contributes_a_prefix(): void
    {
        $router = new Router();
        $router->register(GroupReferencingController::class);

        self::assertSame('index', $router->match('GET', '/reports')->route->controllerMethod);
    }

    public function test_a_middlewares_own_route_prefix_must_start_with_a_slash(): void
    {
        $router = new Router();

        $this->expectException(InvalidRoutePathException::class);
        $this->expectExceptionMessage('#[RoutePrefix("bad")]');

        $router->register(UnrootedMiddlewarePrefixController::class);
    }

    /**
     * @return array{httpMethod:string,pathTemplate:string,controllerClass:string,controllerMethod:string,status:int,middleware:list<string>,where:array<string,string>}
     */
    private function validRouteEntry(): array
    {
        return ['httpMethod' => 'GET', 'pathTemplate' => '/x', 'controllerClass' => UserController::class, 'controllerMethod' => 'index', 'status' => 200, 'middleware' => [], 'where' => []];
    }

    public function test_from_array_rejects_an_entry_with_an_unexpected_extra_field(): void
    {
        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([[...$this->validRouteEntry(), 'extra' => 'nope']]);
    }

    public function test_from_array_rejects_an_entry_missing_a_required_field(): void
    {
        $entry = $this->validRouteEntry();
        unset($entry['status']);

        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([$entry]);
    }

    public function test_from_array_rejects_two_routes_claiming_the_same_request(): void
    {
        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([
            $this->validRouteEntry(),
            [...$this->validRouteEntry(), 'controllerMethod' => 'show'],
        ]);
    }

    public function test_from_array_accepts_two_routes_with_different_path_templates(): void
    {
        $router = Router::fromArray([
            $this->validRouteEntry(),
            [...$this->validRouteEntry(), 'pathTemplate' => '/y'],
        ]);

        self::assertSame('/x', $router->match('GET', '/x')->route->pathTemplate);
        self::assertSame('/y', $router->match('GET', '/y')->route->pathTemplate);
    }

    public function test_a_constraint_mismatch_is_a_route_miss(): void
    {
        $router = new Router();
        $router->register(ConstrainedRouteController::class);

        self::assertSame(['slug' => 'Kinetis'], $router->match('GET', '/articles/Kinetis')->pathParams);

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/articles/kinetis-2');
    }

    /**
     * A constraint miss is a 405 only when another method's route admits
     * the path; otherwise it is a 404.
     */
    public function test_a_constraint_miss_is_a_405_only_when_another_methods_route_admits_the_path(): void
    {
        $router = Router::fromArray([
            [...$this->validRouteEntry(), 'pathTemplate' => '/items/{id}', 'where' => ['id' => '\d+']],
            [...$this->validRouteEntry(), 'httpMethod' => 'DELETE', 'pathTemplate' => '/items/{id}', 'controllerMethod' => 'destroy', 'where' => ['id' => '[a-z]+']],
        ]);

        try {
            $router->match('GET', '/items/abc');
            self::fail('Expected a MethodNotAllowedException.');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['DELETE'], $e->allowedMethods);
        }

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/items/ABC');
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function catchAllPrecedence(): iterable
    {
        yield 'a static route beats the catch-all' => ['/files/readme', 'readme', []];
        yield 'a deeper route beats the catch-all' => ['/files/x/meta', 'meta', ['id' => 'x']];
        yield 'the catch-all takes one segment' => ['/files/x', 'file', ['path' => 'x']];
        yield 'the catch-all takes a slash-spanning tail' => ['/files/a/b/c', 'file', ['path' => 'a/b/c']];
        yield 'the catch-all takes a tail ending in meta below the deeper route' => ['/files/a/b/meta', 'file', ['path' => 'a/b/meta']];
    }

    /**
     * @param array<string, string> $params
     */
    #[DataProvider('catchAllPrecedence')]
    public function test_a_catch_all_keeps_template_precedence_live_and_after_a_round_trip(string $path, string $method, array $params): void
    {
        $live = new Router();
        $live->register(ConstrainedRouteController::class);
        $reconstructed = Router::fromArray($live->toArray());

        foreach ([$live, $reconstructed] as $router) {
            $match = $router->match('GET', $path);

            self::assertSame($method, $match->route->controllerMethod);
            self::assertSame($params, $match->pathParams);
        }
    }

    public function test_a_round_trip_carries_constraints_in_placeholder_order(): void
    {
        $live = new Router();
        $live->register(ConstrainedRouteController::class);
        $exported = $live->toArray();
        $reconstructed = Router::fromArray($exported);

        self::assertSame($exported, $reconstructed->toArray());

        $byPath = array_column($exported, 'where', 'pathTemplate');
        self::assertSame(['slug' => '[A-Za-z]+'], $byPath['/articles/{slug}']);
        self::assertSame(['path' => '.*'], $byPath['/files/{path}']);
        self::assertSame([], $byPath['/files/readme']);

        $this->expectException(RouteNotFoundException::class);
        $reconstructed->match('GET', '/articles/kinetis-2');
    }

    public function test_a_route_may_constrain_a_placeholder_its_prefix_contributes(): void
    {
        $router = new Router();
        $router->register(PrefixPlaceholderConstraintController::class);

        self::assertSame(['tenant' => 'acme'], $router->match('GET', '/tenants/acme/reports')->pathParams);

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/tenants/ACME/reports');
    }

    public function test_same_shape_routes_with_different_constraints_are_duplicates(): void
    {
        $this->expectException(DuplicateRouteException::class);

        (new Router())->register(SameShapeConstraintConflictController::class);
    }

    public function test_from_array_rejects_same_shape_routes_with_different_constraints(): void
    {
        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([
            [...$this->validRouteEntry(), 'pathTemplate' => '/items/{id}', 'where' => ['id' => '\d+']],
            [...$this->validRouteEntry(), 'pathTemplate' => '/items/{slug}', 'controllerMethod' => 'show', 'where' => ['slug' => '[a-z]+']],
        ]);
    }

    public function test_an_invalid_constraint_registers_none_of_the_controllers_routes_on_every_attempt(): void
    {
        $router = new Router();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $router->register(AtomicConstraintFailureController::class);
                self::fail("Expected an InvalidRoutePathException on attempt {$attempt}.");
            } catch (InvalidRoutePathException $e) {
                self::assertStringContainsString('does not compile', $e->getMessage());
            }
        }

        self::assertSame([], $router->routes());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedCachedConstraints(): iterable
    {
        yield 'not an array' => ['id'];
        yield 'a numeric key' => [['[a-z]+']];
        yield 'a non-string value' => [['id' => 5]];
        yield 'an unknown placeholder' => [['slug' => '[a-z]+']];
        yield 'an empty fragment' => [['id' => '']];
        yield 'an uncompilable fragment' => [['id' => '[z-a]']];
        yield 'a fragment detaching the rest of the route' => [['id' => 'a))|((']];
        yield 'an accepting fragment' => [['id' => 'a(*ACCEPT)']];
    }

    #[DataProvider('malformedCachedConstraints')]
    public function test_from_array_classifies_a_malformed_constraint_as_a_cache_artifact_failure(mixed $where): void
    {
        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([[...$this->validRouteEntry(), 'pathTemplate' => '/x/{id}', 'where' => $where]]);
    }

    public function test_from_array_rejects_an_entry_missing_its_constraints(): void
    {
        $entry = $this->validRouteEntry();
        unset($entry['where']);

        $this->expectException(CacheArtifactExceptionInterface::class);

        Router::fromArray([$entry]);
    }

    public function test_without_controller_keeps_every_other_route_in_matching_order(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(DuplicateRouteControllerA::class);
        $router->register(PrefixedOrderController::class);
        $before = $router->routes();

        $filtered = $router->withoutController(DuplicateRouteControllerA::class);

        self::assertSame(
            array_values(array_filter(
                $before,
                static fn ($route): bool => $route->controllerClass !== DuplicateRouteControllerA::class,
            )),
            $filtered->routes(),
        );
        self::assertSame($before, $router->routes());
    }

    public function test_a_path_only_the_removed_controller_served_is_not_found_for_any_method(): void
    {
        $router = new Router();
        $router->register(UserController::class);
        $router->register(DuplicateRouteControllerA::class);

        $filtered = $router->withoutController(DuplicateRouteControllerA::class);

        foreach (['GET', 'POST'] as $method) {
            try {
                $filtered->match($method, '/dup/1');
                self::fail("Expected a RouteNotFoundException for {$method}.");
            } catch (RouteNotFoundException) {
                // Not MethodNotAllowedException: nothing is left on the path.
            }
        }

        self::assertSame('show', $router->match('GET', '/dup/1')->route->controllerMethod);
    }

    public function test_the_removed_controllers_requests_are_free_to_claim_on_the_copy_only(): void
    {
        $router = new Router();
        $router->register(DuplicateRouteControllerA::class);

        $filtered = $router->withoutController(DuplicateRouteControllerA::class);
        $filtered->register(DuplicateRouteControllerB::class);

        self::assertSame('find', $filtered->match('GET', '/dup/1')->route->controllerMethod);

        $this->expectException(DuplicateRouteException::class);
        $router->register(DuplicateRouteControllerB::class);
    }

    /**
     * Includes a router rebuilt from a compiled artifact, whose classes
     * carry no recorded registration context and would otherwise reject
     * any live register() call.
     */
    public function test_the_removed_controller_registers_again_on_the_copy_as_a_first_registration(): void
    {
        $live = new Router();
        $live->register(DuplicateRouteControllerA::class);

        foreach ([$live, Router::fromArray($live->toArray())] as $router) {
            $filtered = $router->withoutController(DuplicateRouteControllerA::class);
            $filtered->register(DuplicateRouteControllerA::class, [VersionedMiddleware::class]);

            self::assertSame('/v1/dup/{id}', $filtered->match('GET', '/v1/dup/1')->route->pathTemplate);
        }
    }

    public function test_without_a_controller_that_has_no_routes_returns_an_equal_table(): void
    {
        $router = new Router();
        $router->register(UserController::class);

        self::assertSame($router->routes(), $router->withoutController(DuplicateRouteControllerA::class)->routes());
    }

    /**
     * A table where static and placeholder routes share paths: a catch-all
     * and a deeper placeholder route that both rank against `/a` and
     * `/items/new`, and methods split across both kinds.
     *
     * @return list<array{httpMethod:string,pathTemplate:string,controllerClass:class-string,controllerMethod:string,status:int,middleware:list<string>,where:array<string,string>}>
     */
    private function mixedRouteTable(): array
    {
        $entry = $this->validRouteEntry();

        return [
            [...$entry, 'pathTemplate' => '/', 'controllerMethod' => 'root'],
            [...$entry, 'pathTemplate' => '/a', 'controllerMethod' => 'a'],
            [...$entry, 'pathTemplate' => '/a/{rest}', 'controllerMethod' => 'rest', 'where' => ['rest' => '.*']],
            [...$entry, 'pathTemplate' => '/items/new', 'controllerMethod' => 'create'],
            [...$entry, 'httpMethod' => 'PUT', 'pathTemplate' => '/items/new', 'controllerMethod' => 'replace'],
            [...$entry, 'pathTemplate' => '/items/{id}', 'controllerMethod' => 'show'],
            [...$entry, 'httpMethod' => 'POST', 'pathTemplate' => '/items/{id}', 'controllerMethod' => 'update'],
            [...$entry, 'httpMethod' => 'DELETE', 'pathTemplate' => '/{section}/{id}', 'controllerMethod' => 'purge'],
            [...$entry, 'pathTemplate' => '/items/{id}/parts', 'controllerMethod' => 'parts'],
            [...$entry, 'httpMethod' => 'POST', 'pathTemplate' => '/files/{path}', 'controllerMethod' => 'upload', 'where' => ['path' => '.+']],
            [...$entry, 'pathTemplate' => '/files/readme', 'controllerMethod' => 'readme'],
        ];
    }

    /**
     * What match() answers, computed by testing every route in matching
     * order: the first route whose template and method match, the
     * methods of every route whose template matches as the 405 reports
     * them, or null for none.
     *
     * @return RouteMatch|list<string>|null
     */
    private static function scan(Router $router, string $method, string $path): RouteMatch|array|null
    {
        $allowed = [];

        foreach ($router->routes() as $route) {
            $params = $route->matchPath($path);

            if ($params === null) {
                continue;
            }

            if ($route->httpMethod === $method) {
                return new RouteMatch($route, $params);
            }

            $allowed[] = $route->httpMethod;

            if ($route->httpMethod === 'GET') {
                $allowed[] = 'HEAD';
            }
        }

        if ($method === 'HEAD' && in_array('GET', $allowed, true)) {
            return self::scan($router, 'GET', $path);
        }

        return $allowed === [] ? null : MethodNotAllowedException::forPath($path, $allowed)->allowedMethods;
    }

    /**
     * @return RouteMatch|list<string>|null
     */
    private static function answer(Router $router, string $method, string $path): RouteMatch|array|null
    {
        try {
            return $router->match($method, $path);
        } catch (MethodNotAllowedException $e) {
            return $e->allowedMethods;
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * @return iterable<string, array{string, string, string|list<string>|null, array<string, string>}>
     */
    public static function mixedTableRequests(): iterable
    {
        yield 'the root' => ['GET', '/', 'root', []];
        yield 'an empty path is the root' => ['GET', '', 'root', []];
        yield 'a static route beats a deeper catch-all for its own path' => ['GET', '/a', 'a', []];
        yield 'a trailing slash reaches the static route' => ['GET', '/a/', 'a', []];
        yield 'surrounding slashes reach the static route' => ['GET', '//items/new//', 'create', []];
        yield 'the catch-all below the static route' => ['GET', '/a/b/c', 'rest', ['rest' => 'b/c']];
        yield 'a static route beats a placeholder route for its own path' => ['GET', '/items/new', 'create', []];
        yield 'a second static method on the same path' => ['PUT', '/items/new', 'replace', []];
        yield 'a placeholder route takes a method the static path lacks' => ['POST', '/items/new', 'update', ['id' => 'new']];
        yield 'a less specific placeholder route takes a method neither more specific one has' => ['DELETE', '/items/new', 'purge', ['section' => 'items', 'id' => 'new']];
        yield 'a placeholder route' => ['GET', '/items/7', 'show', ['id' => '7']];
        yield 'a deeper placeholder route' => ['GET', '/items/7/parts', 'parts', ['id' => '7']];
        yield 'a catch-all takes a static path for a method the static route lacks' => ['POST', '/files/readme', 'upload', ['path' => 'readme']];
        yield 'a static path shared with a catch-all of another method' => ['GET', '/files/readme/', 'readme', []];
        yield 'a static path lists its static methods first, in matching order' => ['PATCH', '/items/new', ['GET', 'HEAD', 'PUT', 'POST', 'DELETE'], []];
        yield 'HEAD is answered by the GET route' => ['HEAD', '/a', 'a', []];
        yield 'HEAD is answered by a placeholder GET route' => ['HEAD', '/items/7', 'show', ['id' => '7']];
        yield 'a 405 on a static path shared with placeholder routes' => ['PUT', '/files/readme', ['GET', 'HEAD', 'POST', 'DELETE'], []];
        yield 'a 405 with only placeholder routes' => ['PUT', '/items/7', ['GET', 'HEAD', 'POST', 'DELETE'], []];
        yield 'a 404' => ['GET', '/missing/path/here', null, []];
        yield 'a 404 under a static prefix' => ['GET', '/items', null, []];
    }

    /**
     * @param string|list<string>|null $expected the matched controller method, the 405 methods, or null for a 404
     * @param array<string, string> $params
     */
    #[DataProvider('mixedTableRequests')]
    public function test_static_and_placeholder_routes_answer_as_a_scan_in_matching_order(string $method, string $path, string|array|null $expected, array $params): void
    {
        $router = Router::fromArray($this->mixedRouteTable());
        $answer = self::answer($router, $method, $path);
        $scanned = self::scan($router, $method, $path);

        if (!is_string($expected)) {
            self::assertSame($expected, $answer);
            self::assertSame($scanned, $answer);

            return;
        }

        self::assertInstanceOf(RouteMatch::class, $answer);
        self::assertInstanceOf(RouteMatch::class, $scanned);
        self::assertSame($expected, $answer->route->controllerMethod);
        self::assertSame($scanned->route, $answer->route);
        self::assertSame($params, $answer->pathParams);
    }

    public function test_live_and_reconstructed_routers_answer_every_request_as_a_scan_does(): void
    {
        $live = new Router();

        foreach ([ConstrainedRouteController::class, UserController::class, PlaceholderBeforeStaticController::class, MixedAndExactSegmentController::class, MultiVerbController::class] as $controller) {
            $live->register($controller);
        }

        $reconstructed = Router::fromArray($live->toArray());
        $paths = ['/', ''];

        foreach ($live->routes() as $route) {
            $paths[] = $route->pathTemplate;
            $paths[] = $route->pathTemplate . '/';
            $paths[] = (string) preg_replace('/\{[^}]+\}/', 'x', $route->pathTemplate);
            $paths[] = (string) preg_replace('/\{[^}]+\}/', 'a/b', $route->pathTemplate);
        }

        foreach (array_unique($paths) as $path) {
            foreach (['GET', 'POST', 'PUT', 'DELETE', 'HEAD'] as $method) {
                $expected = self::scan($live, $method, $path);

                foreach ([$live, $reconstructed] as $router) {
                    $answer = self::answer($router, $method, $path);
                    $label = "{$method} {$path}";

                    if (!$expected instanceof RouteMatch) {
                        self::assertSame($expected, $answer, $label);

                        continue;
                    }

                    self::assertInstanceOf(RouteMatch::class, $answer, $label);
                    self::assertSame(0, Route::compareForMatching($expected->route, $answer->route), $label);
                    self::assertSame($expected->pathParams, $answer->pathParams, $label);
                }
            }
        }
    }

    public function test_a_copy_without_a_controller_no_longer_answers_its_static_paths(): void
    {
        $router = Router::fromArray([
            ...$this->mixedRouteTable(),
            [...$this->validRouteEntry(), 'pathTemplate' => '/users/self/profile', 'controllerClass' => DuplicateRouteControllerA::class, 'controllerMethod' => 'self'],
        ]);

        self::assertSame('self', $router->match('GET', '/users/self/profile')->route->controllerMethod);

        $this->expectException(RouteNotFoundException::class);
        $router->withoutController(DuplicateRouteControllerA::class)->match('GET', '/users/self/profile');
    }
}
