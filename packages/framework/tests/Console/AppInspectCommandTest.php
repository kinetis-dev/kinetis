<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console;

use Kinetis\Console\AppInspectCommand;
use Kinetis\Console\Output;
use Kinetis\Runtime\ProjectRoot;
use PHPUnit\Framework\TestCase;

/**
 * The fixture project declares one route with a group and a route-level
 * middleware, a global middleware, a command, a listener and one
 * discovery section. Its bootstrap.php throws, so any path that runs the
 * bootstrap chain fails these tests.
 */
final class AppInspectCommandTest extends TestCase
{
    private const string PROJECT_ROOT = __DIR__ . '/Fixtures/InspectProject';

    private const string EXPECTED = <<<'JSON'
        {
            "formatVersion": 1,
            "routes": [
                {
                    "method": "GET",
                    "path": "/__kinetis/ready",
                    "where": {},
                    "status": 200,
                    "controller": "Kinetis\\Http\\Readiness\\ReadinessController::ready",
                    "middleware": []
                },
                {
                    "method": "GET",
                    "path": "/openapi",
                    "where": {},
                    "status": 200,
                    "controller": "Kinetis\\Http\\OpenApi\\DocumentationController::ui",
                    "middleware": [
                        "@openapi"
                    ]
                },
                {
                    "method": "GET",
                    "path": "/openapi.json",
                    "where": {},
                    "status": 200,
                    "controller": "Kinetis\\Http\\OpenApi\\DocumentationController::document",
                    "middleware": [
                        "@openapi"
                    ]
                },
                {
                    "method": "GET",
                    "path": "/orders/{id}",
                    "where": {
                        "id": "\\d+"
                    },
                    "status": 200,
                    "controller": "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\OrderController::show",
                    "middleware": [
                        "@audited",
                        "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\OrderRouteMiddleware"
                    ]
                }
            ],
            "commands": [
                {
                    "name": "app:inspect",
                    "description": "Prints the discovered routes, commands, listeners, middleware and plugin sections as JSON",
                    "handler": "Kinetis\\Console\\AppInspectCommand::run"
                },
                {
                    "name": "build",
                    "description": "Compiles routes, MCP tools/resources, commands, and event listeners ahead of time",
                    "handler": "Kinetis\\Console\\BuildCommand::run"
                },
                {
                    "name": "orders:prune",
                    "description": "Deletes abandoned orders",
                    "handler": "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\PruneOrdersCommand::run"
                },
                {
                    "name": "routes:list",
                    "description": "Displays every discovered route and the full global middleware pipeline",
                    "handler": "Kinetis\\Console\\RoutesListCommand::run"
                }
            ],
            "listeners": {
                "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\OrderPlaced": [
                    {
                        "listener": "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\SendReceipt::onOrderPlaced",
                        "priority": 50,
                        "queued": false
                    }
                ]
            },
            "middleware": {
                "global": [
                    "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\RequestIdMiddleware"
                ],
                "openApi": [],
                "groups": {
                    "audited": [
                        "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\AuditMiddleware"
                    ],
                    "openapi": []
                }
            },
            "plugins": {
                "Kinetis\\Tests\\Console\\Fixtures\\InspectProject\\InspectSection": {
                    "entries": [
                        "nightly-report"
                    ]
                }
            }
        }

        JSON;

    /**
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function execute(): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);

        $command = new AppInspectCommand(new ProjectRoot(self::PROJECT_ROOT), new Output($stdout, $stderr, false, false));
        $exitCode = $command->run();

        rewind($stdout);
        rewind($stderr);

        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    public function test_prints_the_discovered_structure_as_one_sorted_json_document(): void
    {
        [$exitCode, $stdout, $stderr] = self::execute();

        self::assertSame(0, $exitCode);
        self::assertSame('', $stderr);
        self::assertSame(self::EXPECTED, $stdout);
    }

    public function test_writes_no_compiled_cache(): void
    {
        $cacheDirectory = self::PROJECT_ROOT . '/.kinetis-cache';
        self::assertDirectoryDoesNotExist($cacheDirectory);

        self::execute();

        self::assertDirectoryDoesNotExist($cacheDirectory);
    }

    public function test_an_environment_value_never_appears_in_the_document(): void
    {
        $secret = 'inspect-secret-' . bin2hex(random_bytes(8));
        putenv("APP_INSPECT_SECRET={$secret}");
        $_ENV['APP_INSPECT_SECRET'] = $secret;

        try {
            [, $stdout] = self::execute();
        } finally {
            putenv('APP_INSPECT_SECRET');
            unset($_ENV['APP_INSPECT_SECRET']);
        }

        self::assertStringNotContainsString($secret, $stdout);
        self::assertStringNotContainsString('APP_INSPECT_SECRET', $stdout);
    }
}
