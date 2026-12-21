<?php

declare(strict_types=1);

namespace Kinetis\Container;

use Kinetis\Container\Exception\ContainerException;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;

/**
 * Builds a class instance by resolving each of its constructor's typed
 * parameters through the given container. Used by both AppScope and
 * RequestScope so autowiring behaves identically regardless of which
 * scope triggered it.
 *
 * A class- or interface-typed parameter's declared default, or its
 * nullable type, stands in only for a dependency the container would not
 * attempt at all. See {@link https://kinetis.dev/docs/container.html} for that rule.
 *
 * The constructor is reflected once per class, on its first build, into
 * a list of {@see ParameterPlan}s that every later build replays, or the
 * note that the class has no constructor at all. A plan
 * holds class-level metadata only (parameter names, the type id to ask
 * the container for, nullability, where a default comes from), never an
 * instance or a resolved binding, so every build still asks the
 * container for each dependency, against whatever is bound at that
 * moment, in its own scope. The map grows with the set of classes built
 * and is exempt from NoStaticPropertiesRule for that reason (see
 * phpstan.neon).
 */
final class Autowire
{
    /**
     * Each instantiable class's constructor parameters, in order; empty
     * for a constructor without parameters, and false when no class in
     * its hierarchy declares a constructor.
     *
     * @var array<class-string, list<ParameterPlan>|false>
     */
    private static array $plans = [];

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public static function instantiate(string $class, ContainerInterface $container): object
    {
        $plan = self::$plans[$class] ??= self::plan($class);

        if ($plan === false) {
            return new $class();
        }

        $arguments = [];

        foreach ($plan as $parameter) {
            $arguments[] = self::resolveParameter($parameter, $container, $class);
        }

        return new $class(...$arguments);
    }

    /**
     * Whether building $class runs none of its own code: no class in its
     * hierarchy declares a constructor, so `new` only initialises
     * properties to their constant defaults. Such a build cannot resolve
     * anything or suspend. A class that cannot be instantiated throws
     * here as it does from instantiate().
     *
     * @internal RequestScope's check before it tracks a construction.
     * @param class-string $class
     */
    public static function isConstructorless(string $class): bool
    {
        return (self::$plans[$class] ??= self::plan($class)) === false;
    }

    /**
     * Whether the container could supply `$id`: something registered it,
     * or a class of that name is declared. Registration is read through
     * isRegistered() on a request scope, whose has() also answers true
     * for any autowirable class. An enum is declared and is never a
     * container's to build, so an unregistered one is absent alongside
     * an unregistered interface, the types an optional dependency is
     * written against. Anything else is resolved, and every failure that
     * resolution meets propagates.
     *
     * @internal Shared with Kinetis\Http\Dispatcher, so a dependency
     *           behaves the same in a constructor and in a controller
     *           method signature.
     */
    public static function isAvailable(ContainerInterface $container, string $id): bool
    {
        $registered = $container instanceof RequestScope
            ? $container->isRegistered($id)
            : $container->has($id);

        return $registered || (class_exists($id) && !enum_exists($id));
    }

    /**
     * Reflects $class's constructor. A class that cannot be instantiated
     * throws here and leaves no plan, so every attempt fails the same way.
     *
     * @param class-string $class
     * @return list<ParameterPlan>|false false when no constructor is declared
     */
    private static function plan(string $class): array|false
    {
        try {
            $reflection = new ReflectionClass($class);
        // Unreachable through AppScope/RequestScope, which only ever pass an
        // already-verified class-string. Kept because this method is public
        // and PHP does not enforce the class-string<T> phpdoc at runtime for
        // external callers.
        // @phpstan-ignore-next-line catch.neverThrown
        } catch (ReflectionException $e) {
            throw new ContainerException("Cannot autowire \"{$class}\": {$e->getMessage()}", previous: $e);
        }

        if (!$reflection->isInstantiable()) {
            throw new ContainerException(
                "Cannot autowire \"{$class}\": it is not instantiable (interface, abstract class, or enum)."
            );
        }

        $constructor = $reflection->getConstructor();

        return $constructor === null
            ? false
            : array_map(ParameterPlan::fromReflection(...), $constructor->getParameters());
    }

    /**
     * One constructor parameter's value: the container's when the
     * parameter is class- or interface-typed and that dependency is
     * available, then the parameter's own declared default, then null if
     * the type allows it. A builtin, union or intersection type is never
     * resolved from the container.
     */
    private static function resolveParameter(
        ParameterPlan $parameter,
        ContainerInterface $container,
        string $class,
    ): mixed {
        $id = $parameter->id;

        if ($id !== null && self::isAvailable($container, $id)) {
            return $container->get($id);
        }

        if ($parameter->hasDefault()) {
            return $parameter->defaultValue();
        }

        if ($parameter->allowsNull) {
            return null;
        }

        if ($id !== null) {
            // Nothing to stand in for the dependency, so the container
            // states the absence in its own terms, naming the id.
            return $container->get($id);
        }

        throw new ContainerException(
            "Cannot autowire \"{$class}\": parameter \"\${$parameter->name}\" has no class type, "
            . 'union/intersection types are not supported, and no default value is available.'
        );
    }
}
