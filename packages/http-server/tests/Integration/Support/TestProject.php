<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Integration\Support;

/**
 * A throwaway project root for the integration application, laid out as
 * one that installed this package: its source copied so discovery finds
 * its routes, a `vendor` directory whose entries link to this package's
 * own, so package discovery reads the installed packages and runs their
 * bootstraps, and `vendor/bin/kinetis-serve`, the proxy Composer
 * generates for this package's binary, which is what a test runs.
 */
final class TestProject
{
    private function __construct(
        public readonly string $root,
    ) {}

    public static function create(): self
    {
        $root = sys_get_temp_dir() . '/kinetis-http-server-app-' . bin2hex(random_bytes(6));
        $package = dirname(__DIR__, 3);
        self::copy(dirname(__DIR__) . '/App', $root);
        mkdir("{$root}/vendor/bin", recursive: true);

        foreach (scandir("{$package}/vendor") ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && $entry !== 'bin') {
                symlink("{$package}/vendor/{$entry}", "{$root}/vendor/{$entry}");
            }
        }

        // Composer's proxy for a PHP binary, on PHP 8: it names its own
        // directory and the autoloader, then includes the real script.
        file_put_contents("{$root}/vendor/bin/kinetis-serve", "#!/usr/bin/env php\n<?php\n\n"
            . "\$GLOBALS['_composer_bin_dir'] = __DIR__;\n"
            . "\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/..'.'/autoload.php';\n\n"
            . 'return include ' . var_export("{$package}/bin/kinetis-serve", true) . ";\n");

        return new self($root);
    }

    /** The installed entrypoint, `vendor/bin/kinetis-serve`. */
    public function binary(): string
    {
        return $this->root . '/vendor/bin/kinetis-serve';
    }

    public function remove(): void
    {
        self::delete($this->root);
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to);

        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            is_dir("{$from}/{$entry}") ? self::copy("{$from}/{$entry}", "{$to}/{$entry}") : copy("{$from}/{$entry}", "{$to}/{$entry}");
        }
    }

    private static function delete(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            is_dir("{$path}/{$entry}") && !is_link("{$path}/{$entry}") ? self::delete("{$path}/{$entry}") : unlink("{$path}/{$entry}");
        }

        rmdir($path);
    }
}
