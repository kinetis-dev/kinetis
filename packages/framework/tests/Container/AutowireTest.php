<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container;

use Kinetis\Container\AppScope;
use Kinetis\Container\Autowire;
use Kinetis\Container\Exception\ContainerException;
use Kinetis\Container\RequestScope;
use Kinetis\Tests\Container\Fixtures\Counter;
use Kinetis\Tests\Container\Fixtures\Plan\Dependency;
use Kinetis\Tests\Container\Fixtures\Plan\FirstDependency;
use Kinetis\Tests\Container\Fixtures\Plan\Mode;
use Kinetis\Tests\Container\Fixtures\Plan\SecondDependency;
use Kinetis\Tests\Container\Fixtures\Plan\WithDefaults;
use Kinetis\Tests\Container\Fixtures\Plan\WithNullableDependency;
use Kinetis\Tests\Container\Fixtures\Plan\WithRequiredDependency;
use Kinetis\Tests\Container\Fixtures\Plan\WithVariadic;
use Kinetis\Tests\Container\Fixtures\Unresolvable;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Autowire reflects a constructor once and replays that plan. Every test
 * builds the same class more than once, so the later builds run from the
 * plan the first one recorded.
 */
final class AutowireTest extends TestCase
{
    private function request(): RequestScope
    {
        $app = new AppScope();
        $app->boot();

        return $app->createRequestScope();
    }

    public function test_defaults_are_the_declared_ones_on_every_build(): void
    {
        foreach ([1, 2] as $build) {
            $service = $this->request()->get(WithDefaults::class);

            self::assertSame(10, $service->limit, "build {$build}");
            self::assertSame('plan', $service->name, "build {$build}");
            self::assertSame(['a', 'b'], $service->tags, "build {$build}");
            self::assertSame(Mode::Safe, $service->mode, "build {$build}");
            self::assertInstanceOf(FirstDependency::class, $service->dependency, "build {$build}");
            self::assertNull($service->optional, "build {$build}");
        }
    }

    public function test_an_object_default_is_a_new_object_on_every_build(): void
    {
        $first = $this->request()->get(WithDefaults::class);
        $second = $this->request()->get(WithDefaults::class);

        self::assertNotSame($first->dependency, $second->dependency);
    }

    public function test_a_bound_dependency_replaces_the_default_after_a_build_without_it(): void
    {
        $this->request()->get(WithDefaults::class);

        $request = $this->request();
        $bound = new SecondDependency();
        $request->instance(Dependency::class, $bound);
        $service = $request->get(WithDefaults::class);

        self::assertSame($bound, $service->dependency);
        self::assertSame($bound, $service->optional);
    }

    public function test_a_nullable_dependency_is_null_unbound_and_the_binding_once_bound(): void
    {
        $unbound = $this->request()->get(WithNullableDependency::class);

        $request = $this->request();
        $request->bind(Dependency::class, FirstDependency::class);
        $bound = $request->get(WithNullableDependency::class);

        $later = $this->request()->get(WithNullableDependency::class);

        self::assertNull($unbound->dependency);
        self::assertInstanceOf(FirstDependency::class, $bound->dependency);
        self::assertSame($request->get(Dependency::class), $bound->dependency);
        self::assertNull($later->dependency);
    }

    public function test_a_rebinding_after_the_first_build_takes_effect(): void
    {
        $first = $this->request();
        $first->bind(Dependency::class, FirstDependency::class);
        $second = $this->request();
        $second->bind(Dependency::class, SecondDependency::class);

        self::assertInstanceOf(FirstDependency::class, $first->get(WithRequiredDependency::class)->dependency);
        self::assertInstanceOf(SecondDependency::class, $second->get(WithRequiredDependency::class)->dependency);
    }

    public function test_a_variadic_class_parameter_receives_the_one_instance_the_scope_resolves(): void
    {
        foreach ([1, 2] as $build) {
            $request = $this->request();
            $service = $request->get(WithVariadic::class);

            self::assertCount(1, $service->counters, "build {$build}");
            self::assertSame($request->get(Counter::class), $service->counters[0], "build {$build}");
        }
    }

    public function test_request_scoped_dependencies_are_fresh_per_request_and_shared_within_one(): void
    {
        $first = $this->request();
        $second = $this->request();

        $a = $first->get(WithDefaults::class);
        $b = $second->get(WithDefaults::class);

        self::assertNotSame($a->counter, $b->counter);
        self::assertSame($first->get(Counter::class), $a->counter);
        self::assertSame($second->get(Counter::class), $b->counter);
    }

    public function test_an_app_singleton_stays_shared_across_requests(): void
    {
        $app = new AppScope();
        $app->bind(Counter::class);
        $app->boot();

        $a = $app->createRequestScope()->get(WithDefaults::class);
        $b = $app->createRequestScope()->get(WithDefaults::class);

        self::assertSame($app->get(Counter::class), $a->counter);
        self::assertSame($a->counter, $b->counter);
    }

    public function test_an_unresolvable_parameter_fails_the_same_way_on_every_build(): void
    {
        $messages = [];

        foreach ([1, 2] as $_) {
            try {
                Autowire::instantiate(Unresolvable::class, $this->request());
                self::fail('Expected a ContainerException.');
            } catch (ContainerException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertSame(
            'Cannot autowire "' . Unresolvable::class . '": parameter "$name" has no class type, '
            . 'union/intersection types are not supported, and no default value is available.',
            $messages[0],
        );
        self::assertSame($messages[0], $messages[1]);
    }

    public function test_an_unbound_required_dependency_fails_the_same_way_on_every_build(): void
    {
        $failures = [];

        foreach ([1, 2] as $_) {
            try {
                $this->request()->get(WithRequiredDependency::class);
                self::fail('Expected the container to refuse the unbound interface.');
            } catch (Throwable $e) {
                $failures[] = [$e::class, $e->getMessage()];
            }
        }

        self::assertStringContainsString(Dependency::class, $failures[0][1]);
        self::assertSame($failures[0], $failures[1]);
    }

    public function test_a_class_that_cannot_be_instantiated_fails_on_every_attempt(): void
    {
        foreach ([1, 2] as $_) {
            try {
                Autowire::instantiate(Dependency::class, $this->request());
                self::fail('Expected a ContainerException.');
            } catch (ContainerException $e) {
                self::assertSame(
                    'Cannot autowire "' . Dependency::class
                    . '": it is not instantiable (interface, abstract class, or enum).',
                    $e->getMessage(),
                );
            }
        }
    }
}
