<?php

declare(strict_types=1);

namespace Kinetis\Bench;

use Kinetis\Cache\Compiler;
use Kinetis\Container\AppScope;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Nyholm\Psr7\ServerRequest;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Per-request cost of Kernel::handle() in the persistent-worker steady
 * state: one booted AppScope, Router and Kernel reused for every request,
 * the default global middleware, and a route table of 50 static and 50
 * parameterized routes. Reports wall time and allocated bytes per
 * request for a static route, a parameterized route near the end of the
 * table, and a 404, with no HttpCache (development) and with one
 * (production).
 */
const ITERATIONS = 20_000;
const WARMUP = 1_000;
const ROUTES_PER_KIND = 50;

final class HotPathController
{
    /** @return array{ok: true} */
    public function list(): array
    {
        return ['ok' => true];
    }

    /** @return array{id: string} */
    public function show(string $id): array
    {
        return ['id' => $id];
    }
}

$routes = [];

for ($i = 0; $i < ROUTES_PER_KIND; $i++) {
    $routes[] = [
        'httpMethod' => 'GET', 'pathTemplate' => "/static/{$i}/items", 'controllerClass' => HotPathController::class,
        'controllerMethod' => 'list', 'status' => 200, 'middleware' => [], 'where' => [],
    ];
    $routes[] = [
        'httpMethod' => 'GET', 'pathTemplate' => "/param/{$i}/items/{id}", 'controllerClass' => HotPathController::class,
        'controllerMethod' => 'show', 'status' => 200, 'middleware' => [], 'where' => [],
    ];
}

$app = new AppScope();
$app->boot();
$router = Router::fromArray($routes);

$kernels = [
    'development' => new Kernel($app, $router),
    'production' => new Kernel($app, $router, httpCache: (new Compiler())->compile($router)->http),
];

$last = ROUTES_PER_KIND - 1;
$scenarios = [
    'static' => "/static/{$last}/items",
    'parameterized' => "/param/{$last}/items/42",
    'not found' => '/missing/path',
];

/**
 * @return array{float, float}
 */
function measure(Kernel $kernel, string $path): array
{
    for ($i = 0; $i < WARMUP; $i++) {
        $kernel->handle(new ServerRequest('GET', $path));
    }

    gc_collect_cycles();
    $memoryBefore = memory_get_usage();
    $start = hrtime(true);

    for ($i = 0; $i < ITERATIONS; $i++) {
        $kernel->handle(new ServerRequest('GET', $path));
    }

    $elapsed = hrtime(true) - $start;

    // Peak growth over one request: allocations a request makes and
    // releases, which memory_get_usage() before and after cannot see.
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $kernel->handle(new ServerRequest('GET', $path));
    $allocated = memory_get_peak_usage() - $base;

    if (memory_get_usage() - $memoryBefore > 1024 * 1024) {
        fwrite(STDERR, "warning: memory grew across iterations\n");
    }

    return [$elapsed / ITERATIONS / 1_000, $allocated];
}

foreach ($kernels as $mode => $kernel) {
    foreach ($scenarios as $label => $path) {
        [$microseconds, $bytes] = measure($kernel, $path);
        printf("%-12s %-14s %8.2f us/request %8d bytes peak/request\n", $mode, $label, $microseconds, $bytes);
    }
}
