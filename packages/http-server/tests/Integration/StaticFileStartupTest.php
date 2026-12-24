<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration;

use Kinetis\HttpServer\Tests\Integration\Support\TestProject;
use Kinetis\HttpServer\Tests\Support\ServerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A static file setting `kinetis-serve` refuses stops it before it
 * binds or forks: one line on standard error and exit status 1.
 */
final class StaticFileStartupTest extends TestCase
{
    private static ?TestProject $project = null;

    public static function setUpBeforeClass(): void
    {
        self::$project = TestProject::create();
        $root = self::$project->root;
        mkdir("{$root}/public");

        // The scanned ini files without the ones loading ext-eio.
        mkdir("{$root}/ini-without-eio");

        foreach (array_filter(array_map('trim', explode(',', (string) php_ini_scanned_files()))) as $ini) {
            if (preg_match('/^\s*extension\s*=\s*"?eio(\.so)?"?\s*$/mi', (string) file_get_contents($ini)) !== 1) {
                copy($ini, "{$root}/ini-without-eio/" . basename($ini));
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$project?->remove();
        self::$project = null;
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusals(): iterable
    {
        yield 'missing root' => [['APP_STATIC_ROOT' => 'missing'], 'APP_STATIC_ROOT must name a readable directory, got missing.'];
        yield 'CR LF in a value' => [['APP_STATIC_CACHE_CONTROL' => "/assets/=no-cache\r\nSet-Cookie: a=b"], 'APP_STATIC_CACHE_CONTROL must not contain a control character.'];
        yield 'duplicate prefix' => [['APP_STATIC_CACHE_CONTROL' => '/assets/=no-cache;/assets/=no-store'], 'APP_STATIC_CACHE_CONTROL names the prefix /assets/ twice.'];
        yield 'no ext-eio' => [['PHP_INI_SCAN_DIR' => 'ini-without-eio'], 'APP_STATIC_ROOT needs ext-eio, which reads files without blocking the event loop; install it with `pie install osmanov/pecl-eio:^4.0.2`.'];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('refusals')]
    public function test_a_refused_setting_stops_the_start_with_one_line(array $env, string $line): void
    {
        $project = self::$project ?? throw new RuntimeException('The project is not set up.');

        if (isset($env['PHP_INI_SCAN_DIR'])) {
            $env['PHP_INI_SCAN_DIR'] = "{$project->root}/{$env['PHP_INI_SCAN_DIR']}";
        }

        $server = ServerProcess::launch($project->binary(), [
            'APP_ENV' => 'production',
            'APP_STATIC_ROOT' => 'public',
            ...$env,
        ]);

        try {
            self::assertSame(1, $server->waitForExit(10.0));
            self::assertSame($line . "\n", $server->output());
        } finally {
            $server->stop();
        }
    }
}
