<?php

declare(strict_types=1);

namespace Kinetis\Console;

use JsonException;
use Kinetis\Cache\CompiledCache;
use Kinetis\Cache\Compiler;
use Kinetis\Cache\DiscoveryContext;
use Kinetis\Console\Attributes\Command;
use Kinetis\Runtime\ProjectRoot;

/**
 * `app:inspect` — the application's discovered structure as one JSON
 * document on STDOUT: routes, commands, event listeners, attribute-
 * declared middleware and every installed discovery section's compiled
 * data. The document's schema is documented in the CLI guide.
 *
 * The source is a fresh compile through the same
 * {@see Compiler::compileProject()} call `kinetis build` publishes, so
 * the document reflects the current source rather than a published
 * artifact, and nothing is written. `bootstrap: false`, and no
 * {@see \Kinetis\Cache\BootSequence::run()} of its own: discovery reads
 * attributes and Composer metadata only, so no package bootstrap or
 * `bootstrap.php` runs and no service is constructed. Middleware the
 * bootstrap registers on `AppScope` is therefore absent; `routes:list`
 * prints that full pipeline.
 *
 * The compiled HTTP section's binding and hydration plans are omitted:
 * they are the dispatcher's internal format, not application structure.
 */
final readonly class AppInspectCommand
{
    public const int FORMAT_VERSION = 1;

    public function __construct(
        private ProjectRoot $projectRoot,
        private Output $output,
    ) {}

    /**
     * @throws JsonException
     */
    #[Command('app:inspect', description: 'Prints the discovered routes, commands, listeners, middleware and plugin sections as JSON', bootstrap: false)]
    public function run(): int
    {
        $compiled = new Compiler()->compileProject(new DiscoveryContext($this->projectRoot->path));

        $this->output->write(json_encode(
            self::document($compiled),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n");

        return 0;
    }

    /**
     * Maps are emitted as objects even when empty, so a consumer reads
     * the same JSON type whatever the application declares.
     *
     * @return array<string, mixed>
     */
    private static function document(CompiledCache $compiled): array
    {
        $routes = $compiled->http->routes;
        usort(
            $routes,
            static fn (array $a, array $b): int => [$a['pathTemplate'], $a['httpMethod']] <=> [$b['pathTemplate'], $b['httpMethod']],
        );

        $commands = $compiled->commands->commands;
        usort($commands, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        $listeners = $compiled->events->listeners;
        ksort($listeners);

        $groups = $compiled->http->middlewareGroups;
        ksort($groups);

        $plugins = $compiled->plugins->data;
        ksort($plugins);

        return [
            'formatVersion' => self::FORMAT_VERSION,
            'routes' => array_map(static fn (array $route): array => [
                'method' => $route['httpMethod'],
                'path' => $route['pathTemplate'],
                'where' => (object) $route['where'],
                'status' => $route['status'],
                'controller' => "{$route['controllerClass']}::{$route['controllerMethod']}",
                'middleware' => $route['middleware'],
            ], $routes),
            'commands' => array_map(static fn (array $command): array => [
                'name' => $command['name'],
                'description' => $command['description'],
                'handler' => "{$command['controllerClass']}::{$command['controllerMethod']}",
            ], $commands),
            // Each event's listeners stay in dispatch order.
            'listeners' => (object) array_map(
                static fn (array $entries): array => array_map(static fn (array $entry): array => [
                    'listener' => "{$entry['class']}::{$entry['method']}",
                    'priority' => $entry['priority'],
                    'queued' => $entry['queued'],
                ], $entries),
                $listeners,
            ),
            // Each list stays in pipeline order, outermost first.
            'middleware' => [
                'global' => $compiled->http->globalMiddleware,
                'openApi' => $compiled->http->openApiMiddleware,
                'groups' => (object) $groups,
            ],
            'plugins' => (object) $plugins,
        ];
    }
}
