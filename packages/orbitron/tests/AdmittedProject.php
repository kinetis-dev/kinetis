<?php

declare(strict_types=1);

namespace Kinetis\Orbitron\Tests;

use JsonException;
use RuntimeException;

/**
 * A throwaway project root in the layout Orbitron admits: the Composer
 * manifest mapping one production and one test namespace, and the
 * directories they map to.
 *
 * The PSR-4 prefix is unique per fixture, so two fixtures in one PHPUnit
 * process never declare the same class.
 */
final class AdmittedProject
{
    /** @var list<string> */
    public const array DIRECTORIES = ['src', 'src/Http', 'tests', 'tests/Http'];

    public readonly string $root;
    public readonly string $production;
    public readonly string $test;

    /**
     * @throws JsonException
     */
    public function __construct()
    {
        $suffix = 'N' . bin2hex(random_bytes(6));
        $root = sys_get_temp_dir() . '/orbitron-project-' . $suffix;

        if (!mkdir($root, 0o700, true)) {
            throw new RuntimeException("Could not create the fixture root {$root}.");
        }

        $this->root = $root;
        $this->production = "ProjectFixture\\{$suffix}\\";
        $this->test = "ProjectFixture\\{$suffix}\\Tests\\";

        $this->writeManifest((string) json_encode([
            'autoload' => ['psr-4' => [$this->production => 'src/']],
            'autoload-dev' => ['psr-4' => [$this->test => 'tests/']],
        ], JSON_THROW_ON_ERROR));

        foreach (self::DIRECTORIES as $directory) {
            if (!mkdir($this->path($directory), 0o700, true)) {
                throw new RuntimeException("Could not create the fixture directory {$directory}.");
            }
        }
    }

    public function path(string $relative): string
    {
        return $this->root . '/' . $relative;
    }

    public function writeManifest(string $contents): void
    {
        file_put_contents($this->path('composer.json'), $contents);
    }

    /**
     * Every path under the root, relative and sorted: what a test reads
     * to prove that a call changed nothing.
     *
     * @return list<string>
     */
    public function tree(): array
    {
        $paths = [];

        self::collect($this->root, '', $paths);
        sort($paths, SORT_STRING);

        return $paths;
    }

    public function remove(): void
    {
        self::delete($this->root);
    }

    /**
     * @param list<string> $paths
     * @param-out list<string> $paths
     */
    private static function collect(string $absolute, string $relative, array &$paths): void
    {
        foreach (scandir($absolute) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $relative === '' ? $entry : "{$relative}/{$entry}";
            $paths[] = $child;

            // A symlink is recorded and never descended: one pointing
            // outside the fixture would otherwise list a directory this
            // does not own.
            if (!is_link("{$absolute}/{$entry}") && is_dir("{$absolute}/{$entry}")) {
                self::collect("{$absolute}/{$entry}", $child, $paths);
            }
        }
    }

    private static function delete(string $path): void
    {
        // is_link() first, for the same reason: a symlinked directory is
        // unlinked, never walked into.
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::delete("{$path}/{$entry}");
            }
        }

        @rmdir($path);
    }
}
