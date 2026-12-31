<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\Exception\CircularDependencyException;
use Kinetis\Container\Exception\ContainerException;
use Kinetis\Container\Exception\DisconnectedRequestScopeException;
use Kinetis\Container\Exception\NotFoundException;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Form\FormLimits;
use Kinetis\Http\TrustedProxies;
use Kinetis\Logging\ErrorLogLogger;
use Kinetis\Runtime\AppEnvironment;
use Kinetis\Tests\Container\Fixtures\CircularA;
use Kinetis\Tests\Container\Fixtures\Counter;
use Kinetis\Tests\Container\Fixtures\OptionalInterface;
use Kinetis\Tests\Container\Fixtures\ServiceA;
use Kinetis\Tests\Container\Fixtures\ServiceB;
use Kinetis\Tests\Container\Fixtures\ThrowingDestructor;
use Kinetis\Tests\Container\Fixtures\Unresolvable;
use Kinetis\Tests\Container\Fixtures\WithDefault;
use Kinetis\Tests\Container\Fixtures\WithOptionalInterfaceDependency;
use Kinetis\Tests\Container\Fixtures\WithOptionalUnresolvableDependency;
use Kinetis\Tests\Container\Fixtures\WithRequestScopeDependency;
use Kinetis\Tests\Container\Fixtures\WithRequiredUnresolvableDependency;
use Kinetis\SimpleCache\Exception\SimpleCacheUnavailableException;
use Kinetis\SimpleCache\AtomicAddInterface;
use Kinetis\SimpleCache\AtomicConsumeInterface;
use Kinetis\SimpleCache\AtomicCounterInterface;
use Kinetis\SimpleCache\AtomicLockInterface;
use Kinetis\SimpleCache\CacheCoordinator;
use Kinetis\SimpleCache\NullSimpleCache;
use Kinetis\SimpleCache\UnavailableSimpleCache;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Fixtures\InMemorySimpleCache;
use Kinetis\Tests\Http\Fixtures\GlobalMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use WeakReference;

final class AppScopeTest extends TestCase
{
    public function test_autowires_a_class_with_no_explicit_binding(): void
    {
        $app = new AppScope();

        $counter = $app->get(Counter::class);

        self::assertInstanceOf(Counter::class, $counter);
    }

    public function test_an_unregistered_class_is_never_promoted_to_a_shared_singleton(): void
    {
        $app = new AppScope();
        $app->boot();

        // Autowired because the class exists, but a fresh instance every
        // call; only an explicit registration creates a shared singleton,
        // so per-request state can't leak across requests through a stray
        // get() on the app scope.
        self::assertNotSame($app->get(Counter::class), $app->get(Counter::class));
    }

    public function test_shared_binding_returns_the_same_instance(): void
    {
        $app = new AppScope();
        $app->bind(Counter::class);

        self::assertSame($app->get(Counter::class), $app->get(Counter::class));
    }

    public function test_non_shared_binding_returns_a_new_instance_each_time(): void
    {
        $app = new AppScope();
        $app->bind(Counter::class, shared: false);

        self::assertNotSame($app->get(Counter::class), $app->get(Counter::class));
    }

    public function test_instance_binding_returns_the_exact_given_object(): void
    {
        $app = new AppScope();
        $counter = new Counter();

        $app->instance(Counter::class, $counter);

        self::assertSame($counter, $app->get(Counter::class));
    }

    public function test_autowiring_resolves_nested_dependencies(): void
    {
        $app = new AppScope();

        $serviceB = $app->get(ServiceB::class);

        self::assertInstanceOf(ServiceA::class, $serviceB->serviceA);
        self::assertSame(1, $serviceB->serviceA->counter->count);
    }

    public function test_autowiring_uses_default_value_when_no_binding_exists(): void
    {
        $app = new AppScope();

        $service = $app->get(WithDefault::class);

        self::assertSame(10, $service->limit);
    }

    public function test_binding_after_boot_throws(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(ContainerException::class);
        $app->bind(Counter::class);
    }

    public function test_instance_registration_after_boot_throws(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(ContainerException::class);
        $app->instance(Counter::class, new Counter());
    }

    public function test_get_on_unknown_id_throws_not_found_exception(): void
    {
        $app = new AppScope();

        $this->expectException(NotFoundException::class);
        $app->get('does-not-exist');
    }

    public function test_circular_dependency_is_detected(): void
    {
        $app = new AppScope();

        $this->expectException(CircularDependencyException::class);
        $app->get(CircularA::class);
    }

    public function test_unresolvable_constructor_parameter_throws(): void
    {
        $app = new AppScope();

        $this->expectException(ContainerException::class);
        $app->get(Unresolvable::class);
    }

    // --- AppScope resolves itself. An optional class- or
    // interface-typed parameter: absence versus a broken dependency. ---

    public function test_app_scope_resolves_to_the_exact_same_instance_after_boot(): void
    {
        $app = new AppScope();
        $app->boot();

        self::assertSame($app, $app->get(AppScope::class));
    }

    public function test_an_unregistered_interface_typed_parameter_falls_back_to_its_default(): void
    {
        $app = new AppScope();

        $service = $app->get(WithOptionalInterfaceDependency::class);

        self::assertNull($service->thing);
    }

    /**
     * A bound factory that throws is the dependency's own failure, not
     * its absence, so the parameter's default never stands in for it.
     */
    public function test_a_bound_factory_that_throws_propagates_through_an_optional_parameter(): void
    {
        $app = new AppScope();
        $app->bind(
            OptionalInterface::class,
            static fn (): OptionalInterface => throw new RuntimeException('backend offline'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('backend offline');

        $app->get(WithOptionalInterfaceDependency::class);
    }

    public function test_a_concrete_class_typed_parameter_that_fails_to_autowire_propagates(): void
    {
        $app = new AppScope();

        try {
            $app->get(WithOptionalUnresolvableDependency::class);

            self::fail('Expected resolution to fail.');
        } catch (ContainerException $e) {
            self::assertStringContainsString(Unresolvable::class, $e->getMessage());
            self::assertStringContainsString('$name', $e->getMessage());
        }
    }

    public function test_a_required_unresolvable_class_typed_parameter_still_throws(): void
    {
        $app = new AppScope();

        $this->expectException(ContainerException::class);
        $app->get(WithRequiredUnresolvableDependency::class);
    }

    public function test_creating_a_request_scope_before_boot_throws(): void
    {
        $app = new AppScope();

        $this->expectException(ContainerException::class);
        $app->createRequestScope();
    }

    public function test_creating_a_request_scope_after_boot_succeeds(): void
    {
        $app = new AppScope();
        $app->boot();

        self::assertInstanceOf(RequestScope::class, $app->createRequestScope());
    }

    public function test_resolving_request_scope_directly_from_app_scope_throws(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(DisconnectedRequestScopeException::class);
        $this->expectExceptionMessage('Cannot resolve RequestScope from AppScope');
        $app->get(RequestScope::class);
    }

    public function test_autowiring_a_class_needing_request_scope_through_app_scope_throws(): void
    {
        // The real hazard this guards: a class meant to be resolved
        // through a request's own scope (route middleware, a controller)
        // accidentally resolved through AppScope instead (directly, or as
        // a dependency of something else AppScope resolves) must fail
        // loudly rather than silently receive a disconnected RequestScope.
        $app = new AppScope();
        $app->boot();

        $this->expectException(DisconnectedRequestScopeException::class);
        $this->expectExceptionMessage('WithRequestScopeDependency');
        $app->get(WithRequestScopeDependency::class);
    }

    public function test_a_real_request_scope_still_resolves_itself_normally(): void
    {
        // The guard only fires on AppScope's own resolution path; a
        // RequestScope resolving RequestScope::class through itself (the
        // self-injection every real request relies on) is untouched.
        $app = new AppScope();
        $app->boot();
        $scope = $app->createRequestScope();

        self::assertSame($scope, $scope->get(RequestScope::class));
    }

    public function test_middlewares_returns_registered_classes_in_registration_order(): void
    {
        $app = new AppScope();
        $app->middleware(GlobalMiddleware::class);

        self::assertSame([GlobalMiddleware::class], $app->middlewares());
    }

    public function test_middlewares_is_empty_when_nothing_was_registered(): void
    {
        $app = new AppScope();

        self::assertSame([], $app->middlewares());
    }

    public function test_registering_middleware_after_boot_throws(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(ContainerException::class);
        $app->middleware(GlobalMiddleware::class);
    }

    #[DataProvider('environments')]
    public function test_boot_defaults_the_logger_to_error_log_in_every_environment(AppEnvironment $environment): void
    {
        $app = new AppScope();
        $app->instance(AppEnvironment::class, $environment);
        $app->boot();

        self::assertInstanceOf(ErrorLogLogger::class, $app->get(LoggerInterface::class));
    }

    #[DataProvider('environments')]
    public function test_a_consumer_registered_logger_wins_over_the_default(AppEnvironment $environment): void
    {
        $app = new AppScope();
        $logger = new NullLogger();
        $app->instance(AppEnvironment::class, $environment);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        self::assertSame($logger, $app->get(LoggerInterface::class));
    }

    /**
     * @return iterable<string, array{AppEnvironment}>
     */
    public static function environments(): iterable
    {
        foreach (AppEnvironment::cases() as $environment) {
            yield $environment->value => [$environment];
        }
    }

    public function test_boot_registers_the_detected_app_environment(): void
    {
        $app = new AppScope();
        $app->boot();

        self::assertInstanceOf(AppEnvironment::class, $app->get(AppEnvironment::class));
    }

    public function test_boot_registers_a_config_snapshot_by_default(): void
    {
        $app = new AppScope();
        $app->boot();

        self::assertInstanceOf(Config::class, $app->get(Config::class));
    }

    public function test_boot_does_not_override_a_consumer_registered_config(): void
    {
        $app = new AppScope();
        $config = new Config(['DB_HOST' => 'custom.internal']);
        $app->instance(Config::class, $config);
        $app->boot();

        self::assertSame($config, $app->get(Config::class));
    }

    /**
     * The body ceilings RequestBodyMiddleware enforces and the proxy
     * policy an adapter needs before the Kernel exists. Registered here
     * so an entry point that built neither still runs under what the
     * application configured.
     */
    public function test_boot_registers_the_runtime_policies_the_config_describes(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['MAX_BODY_SIZE' => '4096', 'TRUSTED_PROXIES' => '10.0.0.0/8']));
        $app->boot();

        /** @var FormLimits $limits */
        $limits = $app->get(FormLimits::class);
        /** @var TrustedProxies $proxies */
        $proxies = $app->get(TrustedProxies::class);

        self::assertSame(4096, $limits->maxBodyBytes);
        self::assertTrue($proxies->trusts('10.1.2.3'));
    }

    /**
     * An entry point registers both before the bootstrap chain runs, so
     * `bootstrap.php` can narrow either one. Whatever is bound when the
     * container locks is what boot() leaves there, and so what the
     * entry point reads back and hands to the adapter.
     */
    public function test_boot_leaves_a_pre_registered_runtime_policy_alone(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['MAX_BODY_SIZE' => '4096', 'TRUSTED_PROXIES' => '10.0.0.0/8']));

        // The entry point's own defaults, built from that Config.
        $app->instance(FormLimits::class, new FormLimits(4096));
        $app->instance(TrustedProxies::class, TrustedProxies::fromList(['10.0.0.0/8']));

        // What a bootstrap narrowed them to.
        $limits = new FormLimits(128);
        $proxies = TrustedProxies::fromList(['192.168.0.0/16']);
        $app->instance(FormLimits::class, $limits);
        $app->instance(TrustedProxies::class, $proxies);
        $app->boot();

        self::assertSame($limits, $app->get(FormLimits::class));
        self::assertSame($proxies, $app->get(TrustedProxies::class));
    }

    public function test_boot_registers_a_null_simple_cache_by_default_when_redis_is_not_configured(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $app->boot();

        self::assertInstanceOf(NullSimpleCache::class, $app->get(CacheInterface::class));
    }

    public function test_boot_succeeds_when_redis_is_configured_but_the_driver_package_is_not_installed(): void
    {
        // RedisSimpleCache lives in the separate
        // kinetis/cache-redis package, never installed for core's own test
        // suite; this is the real, always-true "not installed" branch,
        // not a simulated one. Booting survives it: an application that
        // never touches the cache runs unaffected by a stale REDIS_HOST.
        $app = new AppScope();
        $app->instance(Config::class, new Config(['REDIS_HOST' => 'localhost']));
        $app->boot();

        self::assertInstanceOf(UnavailableSimpleCache::class, $app->get(CacheInterface::class));
    }

    public function test_boot_succeeds_when_redis_cluster_is_configured_but_the_driver_package_is_not_installed(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['REDIS_CLUSTER' => 'true', 'REDIS_CLUSTER_SEEDS' => 'node1:7001']));
        $app->boot();

        self::assertInstanceOf(UnavailableSimpleCache::class, $app->get(CacheInterface::class));
    }

    public function test_using_the_cache_without_the_driver_package_throws_naming_the_package(): void
    {
        // The other half: deferring the failure must not mean losing it.
        $app = new AppScope();
        $app->instance(Config::class, new Config(['REDIS_HOST' => 'localhost']));
        $app->boot();

        $cache = $app->get(CacheInterface::class);
        self::assertInstanceOf(CacheInterface::class, $cache);

        $this->expectException(SimpleCacheUnavailableException::class);
        $this->expectExceptionMessage('kinetis/cache-redis');
        $cache->get('anything');
    }

    /**
     * Every operation throws; a partially-working cache would be worse
     * than either failing outright or not existing.
     *
     * @return iterable<string, array{callable(CacheInterface): mixed}>
     */
    public static function cacheOperations(): iterable
    {
        yield 'get' => [static fn (CacheInterface $c): mixed => $c->get('k')];
        yield 'set' => [static fn (CacheInterface $c): mixed => $c->set('k', 'v')];
        yield 'delete' => [static fn (CacheInterface $c): mixed => $c->delete('k')];
        yield 'clear' => [static fn (CacheInterface $c): mixed => $c->clear()];
        yield 'has' => [static fn (CacheInterface $c): mixed => $c->has('k')];
        yield 'getMultiple' => [static fn (CacheInterface $c): mixed => $c->getMultiple(['k'])];
        yield 'setMultiple' => [static fn (CacheInterface $c): mixed => $c->setMultiple(['k' => 'v'])];
        yield 'deleteMultiple' => [static fn (CacheInterface $c): mixed => $c->deleteMultiple(['k'])];
        // Not on CacheInterface, but the same rule applies: the counter
        // must fail loudly rather than report a plausible zero.
        yield 'increment' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicCounterInterface ? $c->increment('k', 60) : null];
        yield 'count' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicCounterInterface ? $c->count('k') : null];
        yield 'consume' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicConsumeInterface ? $c->consume('k') : null];
        yield 'add' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicAddInterface ? $c->add('k', 'v', 60) : null];
        yield 'acquireLock' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicLockInterface ? $c->acquireLock('k', 't', 60) : null];
        yield 'releaseLock' => [static fn (CacheInterface $c): mixed => $c instanceof AtomicLockInterface ? $c->releaseLock('k', 't') : null];
    }

    /**
     * @param callable(CacheInterface): mixed $operation
     */
    #[DataProvider('cacheOperations')]
    public function test_every_unavailable_cache_operation_throws(callable $operation): void
    {
        $this->expectException(SimpleCacheUnavailableException::class);
        $operation(new UnavailableSimpleCache());
    }

    public function test_boot_does_not_override_a_consumer_registered_cache(): void
    {
        $app = new AppScope();
        $cache = new NullSimpleCache();
        $app->instance(CacheInterface::class, $cache);
        $app->boot();

        self::assertSame($cache, $app->get(CacheInterface::class));
    }

    /**
     * The coordinator deduplicates only through the one map it holds, so
     * every resolution in the worker must reach the same instance, built
     * over the cache and logger the scope bound.
     */
    public function test_boot_registers_one_cache_coordinator_over_the_bound_cache(): void
    {
        $app = new AppScope();
        $cache = new InMemorySimpleCache();
        $app->instance(CacheInterface::class, $cache);
        $app->boot();

        $coordinator = $app->get(CacheCoordinator::class);

        self::assertInstanceOf(CacheCoordinator::class, $coordinator);
        self::assertSame($coordinator, $app->get(CacheCoordinator::class));
        self::assertSame($coordinator, $app->createRequestScope()->get(CacheCoordinator::class), 'a request must reach the worker\'s instance');

        $coordinator->remember('bound', null, static fn (): string => 'value');
        self::assertSame('value', $cache->get('bound'), 'the coordinator must write to the bound cache');
    }

    public function test_boot_does_not_override_a_consumer_registered_cache_coordinator(): void
    {
        $app = new AppScope();
        $coordinator = new CacheCoordinator(new NullSimpleCache(), new InMemoryLogger());
        $app->instance(CacheCoordinator::class, $coordinator);
        $app->boot();

        self::assertSame($coordinator, $app->get(CacheCoordinator::class));
    }

    public function test_request_scope_initializers_run_once_each_in_order_before_the_scope_is_returned(): void
    {
        $app = new AppScope();
        $calls = [];
        $app->onRequestScopeCreated(static function (RequestScope $scope) use (&$calls): void {
            $calls[] = ['first', $scope];
            $scope->bind(Counter::class);
        });
        $app->onRequestScopeCreated(static function (RequestScope $scope) use (&$calls): void {
            $calls[] = ['second', $scope];
        });
        $app->boot();

        $one = $app->createRequestScope();
        $two = $app->createRequestScope();

        self::assertSame([['first', $one], ['second', $one], ['first', $two], ['second', $two]], $calls);
        self::assertTrue($one->isRegistered(Counter::class));
        self::assertNotSame($one->get(Counter::class), $two->get(Counter::class));
    }

    public function test_a_request_scope_initializer_cannot_be_registered_after_boot(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot register "request scope initializer": the application container is booted and its bindings are locked.');

        $app->onRequestScopeCreated(static function (RequestScope $scope): void {});
    }

    public function test_a_request_scoped_binding_cannot_be_registered_after_boot(): void
    {
        $app = new AppScope();
        $app->boot();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot register "' . Counter::class . '": the application container is booted and its bindings are locked.');

        $app->bindRequestScoped(Counter::class, static fn (): Counter => new Counter());
    }

    /**
     * The scope is never returned, so its disposal is the only way the
     * cleanup an earlier initializer registered gets to run, and a
     * cleanup failure there never replaces the initializer's own.
     */
    public function test_a_throwing_initializer_disposes_the_scope_and_its_failure_propagates(): void
    {
        $app = new AppScope();
        $cleanedUp = null;
        $app->onRequestScopeCreated(static function (RequestScope $scope) use (&$cleanedUp): void {
            $scope->onDispose(static function () use (&$cleanedUp, $scope): void {
                $cleanedUp = $scope;
            });
            $scope->onDispose(static fn () => throw new \LogicException('cleanup failed'));
        });
        $app->onRequestScopeCreated(static function (): void {
            throw new RuntimeException('initializer failed');
        });
        $app->boot();

        try {
            $app->createRequestScope();
            self::fail('Expected the initializer failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('initializer failed', $e->getMessage());
        }

        self::assertInstanceOf(RequestScope::class, $cleanedUp);
        self::assertTrue($cleanedUp->isDisposed());
    }

    // --- Application lifetime ---

    public function test_dispose_runs_every_callback_in_registration_order(): void
    {
        $app = new AppScope();
        $order = [];
        $app->onDispose(static function () use (&$order): void {
            $order[] = 'first';
        });
        $app->boot();
        // Registered after boot(), which a lazy factory opening a
        // resource on first resolution can only do.
        $app->onDispose(static function () use (&$order): void {
            $order[] = 'second';
        });

        $app->dispose();

        self::assertSame(['first', 'second'], $order);
    }

    /**
     * A callback throwing must not stop the ones after it from closing
     * what they own, and the first failure is what the caller is told,
     * not a later one that happened to run afterwards.
     */
    public function test_every_callback_runs_after_one_fails_and_the_first_failure_is_rethrown(): void
    {
        $app = new AppScope();
        $ran = [];
        $app->onDispose(static function () use (&$ran): void {
            $ran[] = 'before';
        });
        $app->onDispose(static fn () => throw new RuntimeException('first failure'));
        $app->onDispose(static fn () => throw new \LogicException('second failure'));
        $app->onDispose(static function () use (&$ran): void {
            $ran[] = 'after';
        });

        try {
            $app->dispose();
            self::fail('Expected the first callback failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('first failure', $e->getMessage());
        }

        self::assertSame(['before', 'after'], $ran);
        self::assertTrue($app->isDisposed());
    }

    /**
     * The failure a dispose callback cannot report: a retained service
     * whose destructor throws, run by the state release itself rather
     * than by any callback. Without containment PHP would surface that
     * exception from the bindings assignment, leaving every collection
     * after it retained and the scope never marked disposed: a worker
     * still holding what it just tried to close, and still accepting
     * resolutions.
     */
    public function test_a_throwing_destructor_cannot_stop_the_state_wipe_or_leave_the_scope_usable(): void
    {
        $app = new AppScope();
        $app->instance(ThrowingDestructor::class, new ThrowingDestructor('destructor failed'));
        $app->middleware(GlobalMiddleware::class);
        $app->openApiMiddleware(GlobalMiddleware::class);
        $app->boot();

        try {
            $app->dispose();
            self::fail('Expected the destructor failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('destructor failed', $e->getMessage());
        }

        self::assertTrue($app->isDisposed(), 'the scope is marked disposed before its state is released, so a destructor cannot leave it live');
        self::assertFalse($app->has(ThrowingDestructor::class));
        self::assertSame([], $app->middlewares(), 'a collection released after the failing one is still cleared');
        self::assertSame([], $app->openApiMiddlewares());

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('has been disposed');
        $app->get(Counter::class);
    }

    /**
     * dispose() surfaces the first failure, and every callback runs
     * before any state is released, so a destructor failing during the
     * wipe never replaces what a callback already reported.
     */
    public function test_a_dispose_callback_failure_is_preserved_over_a_later_destructor_failure(): void
    {
        $app = new AppScope();
        $app->instance(ThrowingDestructor::class, new ThrowingDestructor('destructor failed'));
        $app->boot();
        $app->onDispose(static fn () => throw new RuntimeException('callback failed'));

        try {
            $app->dispose();
            self::fail('Expected the callback failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('callback failed', $e->getMessage());
        }

        self::assertTrue($app->isDisposed());
        self::assertFalse($app->has(ThrowingDestructor::class));
    }

    /**
     * The destructor a dispose callback brings with it. A callback holds
     * whatever it captured, so its own failure and the destruction of
     * that capture are one release apart, and the release has to be the
     * contained property clear, not the loop variable letting go as
     * dispose() unwinds. Left to the unwind, the captured service's
     * destructor exception replaces the callback's, and the caller is
     * told about a teardown it did not write instead of the hook that
     * actually failed.
     */
    public function test_a_failing_dispose_callback_is_not_replaced_by_its_own_captured_destructor(): void
    {
        $app = new AppScope();
        $app->boot();
        $app->onDispose((static function (): callable {
            $held = new ThrowingDestructor('captured destructor');

            return static function () use ($held): void {
                throw new RuntimeException('callback failed');
            };
        })());

        try {
            $app->dispose();
            self::fail('Expected the callback failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('callback failed', $e->getMessage());
        }

        self::assertTrue($app->isDisposed());
    }

    /**
     * A request-scope initializer is a callable this scope holds for its
     * whole lifetime, so what one captured is destroyed by the release of
     * that list, the same containment the binding table needs, one list
     * over. The dispose-callback list released after the failing one
     * still lets go of what it captured.
     */
    public function test_a_request_scope_initializer_destructor_cannot_abandon_the_list_after_it(): void
    {
        $app = new AppScope();
        $app->onRequestScopeCreated((static function (): callable {
            $held = new ThrowingDestructor('initializer destructor');

            return static function (RequestScope $scope) use ($held): void {};
        })());
        $app->boot();

        $captured = new Counter();
        $stillHeld = WeakReference::create($captured);
        $app->onDispose(static function () use ($captured): void {});
        unset($captured);

        try {
            $app->dispose();
            self::fail('Expected the initializer destructor failure to propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('initializer destructor', $e->getMessage());
        }

        self::assertTrue($app->isDisposed());
        self::assertNull($stillHeld->get(), 'the dispose callbacks released after the failing list let go of what they captured');
    }

    /**
     * The point of disposal for a worker-lifetime container: whatever it
     * retained is released, so nothing it built outlives it through the
     * scope itself.
     */
    public function test_dispose_releases_every_retained_instance_and_registration(): void
    {
        $app = new AppScope();
        $counter = new Counter();
        $app->instance(Counter::class, $counter);
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $app->dispose();

        self::assertFalse($app->has(Counter::class));
        self::assertSame([], $app->middlewares());
        self::assertSame([], $app->openApiMiddlewares());
    }

    public function test_disposing_twice_runs_the_callbacks_once_and_does_not_throw(): void
    {
        $app = new AppScope();
        $calls = 0;
        $app->onDispose(static function () use (&$calls): void {
            ++$calls;
        });

        $app->dispose();
        $app->dispose();

        self::assertSame(1, $calls);
    }

    /**
     * A disposed scope holds nothing any of these would need, so each is
     * refused rather than answered from the cleared state, and the
     * refusal says the scope is disposed, not that its bindings are
     * locked, which is a different and fixable mistake.
     *
     * @param callable(AppScope): void $operation
     */
    #[DataProvider('operationsRefusedAfterDisposal')]
    public function test_every_operation_is_refused_after_disposal(callable $operation): void
    {
        $app = new AppScope();
        $app->dispose();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('has been disposed');

        $operation($app);
    }

    /**
     * @return iterable<string, array{callable(AppScope): void}>
     */
    public static function operationsRefusedAfterDisposal(): iterable
    {
        yield 'bind' => [static fn (AppScope $app) => $app->bind(Counter::class)];
        yield 'instance' => [static fn (AppScope $app) => $app->instance(Counter::class, new Counter())];
        yield 'middleware' => [static fn (AppScope $app) => $app->middleware(GlobalMiddleware::class)];
        yield 'openApiMiddleware' => [static fn (AppScope $app) => $app->openApiMiddleware(GlobalMiddleware::class)];
        yield 'boot' => [static fn (AppScope $app) => $app->boot()];
        yield 'get' => [static fn (AppScope $app) => $app->get(Counter::class)];
        yield 'createRequestScope' => [static fn (AppScope $app) => $app->createRequestScope()];
        yield 'bindRequestScoped' => [static fn (AppScope $app) => $app->bindRequestScoped(Counter::class, static fn (): Counter => new Counter())];
        yield 'onRequestScopeCreated' => [static fn (AppScope $app) => $app->onRequestScopeCreated(static function (RequestScope $scope): void {})];
        yield 'onDispose' => [static fn (AppScope $app) => $app->onDispose(static function (): void {})];
    }

    public function test_an_eager_binding_is_built_by_boot_in_registration_order(): void
    {
        $built = [];
        $app = new AppScope();
        $app->bind('first', static function () use (&$built): Counter {
            $built[] = 'first';

            return new Counter();
        }, eager: true);
        $app->bind('lazy', static function () use (&$built): Counter {
            $built[] = 'lazy';

            return new Counter();
        });
        $app->bind('second', static function () use (&$built): Counter {
            $built[] = 'second';

            return new Counter();
        }, eager: true);

        self::assertSame([], $built);

        $app->boot();

        self::assertSame(['first', 'second'], $built);
        self::assertSame($app->get('first'), $app->get('first'));
        self::assertSame(['first', 'second'], $built, 'an eager binding is remembered, not rebuilt');
    }

    public function test_a_later_bind_or_instance_replaces_the_eager_mark(): void
    {
        $built = [];
        $app = new AppScope();

        foreach (['by-bind', 'by-instance'] as $id) {
            $app->bind($id, static function () use (&$built, $id): Counter {
                $built[] = $id;

                return new Counter();
            }, eager: true);
        }

        $app->bind('by-bind', static function () use (&$built): Counter {
            $built[] = 'replacement';

            return new Counter();
        });
        $own = new Counter();
        $app->instance('by-instance', $own);
        $app->boot();

        self::assertSame([], $built, 'neither replaced factory nor the lazy replacement ran at boot');
        self::assertSame($own, $app->get('by-instance'));
        $app->get('by-bind');
        self::assertSame(['replacement'], $built);
    }

    public function test_an_eager_unshared_binding_is_refused(): void
    {
        $app = new AppScope();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot bind "pool" eagerly: an unshared binding keeps no instance to build at boot.');

        $app->bind('pool', static fn (): Counter => new Counter(), shared: false, eager: true);
    }

    public function test_an_eager_binding_that_fails_fails_boot(): void
    {
        $app = new AppScope();
        $app->bind('pool', static fn (): never => throw new RuntimeException('cannot connect'), eager: true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot connect');

        $app->boot();
    }

    public function test_an_eager_factory_cannot_register_a_binding(): void
    {
        $app = new AppScope();
        $app->bind('pool', static function (AppScope $app): Counter {
            $app->bind('late', Counter::class);

            return new Counter();
        }, eager: true);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot register "late": the application container is booted and its bindings are locked.');

        $app->boot();
    }
}
