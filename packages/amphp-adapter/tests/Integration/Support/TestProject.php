<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\Support;

/**
 * A throwaway project root for the integration application: its source
 * copied so discovery finds its routes, and a `vendor` link to this
 * package's own, so package discovery reads the installed packages and
 * runs their bootstraps as it does in a real application.
 */
final class TestProject
{
    private function __construct(
        public readonly string $root,
    ) {}

    public static function create(): self
    {
        $root = sys_get_temp_dir() . '/kinetis-amphp-app-' . bin2hex(random_bytes(6));
        self::copy(dirname(__DIR__) . '/App', $root);
        symlink(dirname(__DIR__, 3) . '/vendor', $root . '/vendor');

        return new self($root);
    }

    public function remove(): void
    {
        unlink($this->root . '/vendor');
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
