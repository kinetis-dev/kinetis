<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

/**
 * Fetched documentation files on disk, one file per source URL.
 *
 * The cache only stores and reports age; {@see DocsFetcher} decides
 * freshness: a release-tag URL names immutable content and is never
 * fetched again, a `main` URL is fetched again once its copy is older
 * than {@see DocsFetcher::MAIN_TTL_SECONDS}.
 *
 * A write renders into a uniquely named temporary file beside the entry
 * and renames it into place, so a reader sees the previous copy or the
 * complete new one, never a partial file.
 */
final readonly class DocsCache
{
    public function __construct(private string $directory) {}

    /**
     * The standalone server's cache: `$XDG_CACHE_HOME/kinetis/mcp-docs`,
     * else `~/.cache/kinetis/mcp-docs`. A host that embeds the server
     * passes a directory of its own instead.
     *
     * @psalm-taint-escape input_except_sleep the user's own environment names their cache directory, not request input
     */
    public static function defaultDirectory(): string
    {
        $xdg = getenv('XDG_CACHE_HOME');

        if (\is_string($xdg) && str_starts_with($xdg, '/')) {
            return rtrim($xdg, '/') . '/kinetis/mcp-docs';
        }

        $home = getenv('HOME');

        if (\is_string($home) && str_starts_with($home, '/')) {
            return rtrim($home, '/') . '/.cache/kinetis/mcp-docs';
        }

        return sys_get_temp_dir() . '/kinetis-mcp-docs';
    }

    /**
     * The cached copy of $url and its age in seconds, or null when there
     * is none.
     *
     * @return array{text: string, age: int}|null
     */
    public function read(string $url): ?array
    {
        $path = $this->path($url);
        $modified = is_file($path) ? @filemtime($path) : false;
        $text = $modified === false ? false : @file_get_contents($path);

        if ($modified === false || $text === false) {
            return null;
        }

        return ['text' => $text, 'age' => max(0, time() - $modified)];
    }

    /** Stores $text for $url; false when the directory or the file could not be written. */
    public function write(string $url, string $text): bool
    {
        // Two servers can race to create the directory; the is_dir()
        // recheck tells the loser of that race from a real failure.
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return false;
        }

        $path = $this->path($url);
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (@file_put_contents($temporary, $text) !== \strlen($text) || !@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    private function path(string $url): string
    {
        return $this->directory . '/' . hash('sha256', $url) . '.md';
    }
}
