<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Http\Attributes\AsGlobalMiddleware;
use Kinetis\Http\Attributes\AsMiddlewareGroup;
use Kinetis\Http\Attributes\AsOpenApiMiddleware;
use ReflectionClass;

/**
 * Finds every class anywhere under a project's own PSR-4 root(s), plus
 * Kinetis\Http itself, for symmetry with RouteDiscovery and
 * CommandDiscovery, carrying #[AsGlobalMiddleware],
 * #[AsOpenApiMiddleware], or #[AsMiddlewareGroup], returning each as its
 * own already-sorted result: priority descending, ties broken
 * alphabetically by fully-qualified class name so nothing depends on
 * filesystem/scan order. discoverAll() performs exactly one project-wide
 * scan and buckets by attribute, so a class can be discovered as any
 * combination of the three without multiplying the filesystem walk, which
 * matters most under a boot-and-die runtime where discovery reruns on
 * every request. discover() is the single-purpose entry point for any
 * caller that only ever wanted the global list, still exactly one scan
 * when called alone.
 *
 * The first two buckets are flat class-string lists (each is one
 * pipeline). `groups` is a map of group name to its own sorted member
 * list, since a project can declare any number of independent groups;
 * see #[AsMiddlewareGroup] and #[Middleware]'s `@name` references.
 *
 * Route middleware (#[Middleware], Http\Attributes\Middleware) has no
 * equivalent priority/tiebreak scheme, deliberately: it's read straight
 * off ReflectionClass/ReflectionMethod::getAttributes(), which PHP
 * already returns in source declaration order, an explicit,
 * unambiguous ordering with no tie to break. A priority concept only
 * exists here because discovery has no such declaration order to lean
 * on in the first place.
 *
 * Kinetis's own built-in middleware (CorsMiddleware, RateLimitMiddleware,
 * ...) is never attributed this way; each needs app-specific
 * constructor config (allowed origins, a limit) no default could supply,
 * so they stay opt-in via AppScope::middleware()/
 * openApiMiddleware() only.
 *
 * $paths restricts the project-wide scan to one or more sub-paths
 * (relative to each PSR-4 base directory) instead of scanning the whole
 * project. Falls back to the MIDDLEWARE_DISCOVERY_PATHS environment
 * variable (comma-separated) when not passed explicitly, so a project
 * can commit this restriction without every call site needing to know
 * about it.
 *
 * Every key of DiscoveredMiddleware is optional so a caller holding only
 * part of the picture (a test, a bench script) can pass what it has;
 * discoverAll() itself always returns all four.
 *
 * @phpstan-type DiscoveredMiddleware array{
 *     global?: list<class-string>,
 *     openApi?: list<class-string>,
 *     groups?: array<string, list<class-string>>,
 * }
 */
final class GlobalMiddlewareDiscovery
{
    /** The group name DocumentationController references. */
    public const string OPENAPI_GROUP = 'openapi';

    /**
     * @param list<string>|null $paths
     * @return list<class-string>
     */
    public static function discover(DiscoveryContext $context, ?array $paths = null): array
    {
        return self::discoverAll($context, $paths)['global'];
    }

    /**
     * @param list<string>|null $paths
     * @return array{global: list<class-string>, openApi: list<class-string>, groups: array<string, list<class-string>>}
     */
    public static function discoverAll(DiscoveryContext $context, ?array $paths = null): array
    {
        $candidates = [
            ...$context->projectClasses($paths ?? self::pathsFromEnv()),
            ...$context->frameworkClasses('Http'),
            ...$context->packageClasses(),
        ];

        /** @var array<class-string, int> $global */
        $global = [];
        /** @var array<class-string, int> $openApi */
        $openApi = [];
        /** @var array<string, array<class-string, int>> $groups */
        $groups = [];

        foreach ($candidates as $class) {
            $reflection = new ReflectionClass($class);

            $globalAttributes = $reflection->getAttributes(AsGlobalMiddleware::class);
            if ($globalAttributes !== []) {
                $global[$class] = $globalAttributes[0]->newInstance()->priority;
            }

            $openApiAttributes = $reflection->getAttributes(AsOpenApiMiddleware::class);
            if ($openApiAttributes !== []) {
                $openApi[$class] = $openApiAttributes[0]->newInstance()->priority;
            }

            // Repeatable, unlike the three above: every occurrence is its
            // own membership, so all of them are read rather than just
            // getAttributes()[0].
            foreach ($reflection->getAttributes(AsMiddlewareGroup::class) as $attribute) {
                $group = $attribute->newInstance();
                $groups[$group->name][$class] = $group->priority;
            }
        }

        $resolvedGroups = array_map(self::sortedByPriority(...), $groups);

        // #[AsOpenApiMiddleware] classes are also published as the
        // built-in group Kinetis\Http\OpenApi\DocumentationController
        // references, which is how they reach the two routes it serves
        // and nothing else. Always present, empty included: a route
        // referencing a group that does not exist is a startup error,
        // and `routes:list` reads groups from here too.
        $resolvedGroups[self::OPENAPI_GROUP] = self::sortedByPriority($openApi);

        return [
            'global' => self::sortedByPriority($global),
            'openApi' => self::sortedByPriority($openApi),
            'groups' => $resolvedGroups,
        ];
    }

    /**
     * @param array<class-string, int> $priorities
     * @return list<class-string>
     */
    private static function sortedByPriority(array $priorities): array
    {
        $entries = [];

        foreach ($priorities as $class => $priority) {
            $entries[] = [$priority, $class];
        }

        // Highest priority first, then by class name.
        usort($entries, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_column($entries, 1);
    }

    /**
     * @return list<string>
     * @psalm-taint-escape callable operator-set deployment configuration, not request input
     */
    private static function pathsFromEnv(): array
    {
        $value = getenv('MIDDLEWARE_DISCOVERY_PATHS');

        if ($value === false || $value === '') {
            return [];
        }

        return array_map('trim', explode(',', $value));
    }
}
