<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Amp\File\FilesystemDriver;
use DateTimeImmutable;
use DateTimeZone;
use Kinetis\Http\Responses\BufferedResponse;

/**
 * What one server process needs to answer a `GET` or `HEAD` from the
 * document root: the settings, the filesystem driver, and the decisions
 * that need no I/O. Which request paths name a file, and the head of the
 * answer for a file's size and modification time.
 *
 * A path names a file only when nothing about it is doubtful; anything
 * else reaches the application. It is percent-decoded once, split on
 * `/`, and refused when it holds a NUL or a backslash, or a segment that
 * is empty or starts with a dot, which covers `.`, `..` and every
 * dotfile. Its last segment's extension must be in {@see TYPES}. The file
 * it names is the root joined with those segments, so it lies under the
 * root by construction; a symlink inside the root is followed.
 *
 * @internal
 */
final readonly class StaticFiles
{
    /** The extensions served, each with its `Content-Type`; any other is the application's. */
    public const array TYPES = [
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'xml' => 'text/xml; charset=utf-8',
        'svg' => 'image/svg+xml; charset=utf-8',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'wasm' => 'application/wasm',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'crx' => 'application/x-chrome-extension',
        'xpi' => 'application/x-xpinstall',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
    ];

    /** The IMF-fixdate format of `Last-Modified`, for gmdate(). */
    private const string DATE = 'D, d M Y H:i:s \G\M\T';

    public function __construct(
        private StaticFileSettings $settings,
        public FilesystemDriver $files,
    ) {}

    /**
     * The file $path names, and its `Content-Type`, or null when the
     * request belongs to the application.
     *
     * @param string $path the request path as it arrived, still
     *     percent-encoded
     *
     * @return array{string, string, string}|null the file, its type, and
     *     the decoded path the `Cache-Control` rules match
     */
    public function resolve(string $path): ?array
    {
        if ($path === '') {
            return null;
        }

        $decoded = rawurldecode($path);

        if (str_contains($decoded, "\0") || str_contains($decoded, '\\')) {
            return null;
        }

        $segments = explode('/', substr($decoded, 1));

        foreach ($segments as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return null;
            }
        }

        $name = $segments[\count($segments) - 1];
        $dot = strrpos($name, '.');
        $type = $dot === false ? null : (self::TYPES[strtolower(substr($name, $dot + 1))] ?? null);

        if ($type === null) {
            return null;
        }

        return [$this->settings->root . $decoded, $type, $decoded];
    }

    /**
     * The answer to $head for the regular file of $size bytes, last
     * modified at $mtime, that $path names: the response whose headers go
     * out, the `Content-Length` it declares, and the offset in the file
     * its body starts at. A `304` declares no length; a `416` and every
     * `HEAD` send no body.
     *
     * @return array{BufferedResponse, ?int, ?int} the response, its
     *     length, and its body's offset, or null for no body
     */
    public function respond(ParsedHead $head, string $path, string $type, int $size, int $mtime): array
    {
        $etag = 'W/"' . dechex($size) . '-' . dechex($mtime) . '"';
        $modified = gmdate(self::DATE, $mtime);
        $validators = ['ETag' => $etag, 'Last-Modified' => $modified];
        $cache = $this->cacheControl($path);

        if ($cache !== null) {
            $validators['Cache-Control'] = $cache;
        }

        if ($this->notModified($head, $etag, $mtime)) {
            return [new BufferedResponse(304, $validators), null, null];
        }

        $range = $head->method === 'GET' ? $this->range($head, $modified, $size) : null;

        if ($range === false) {
            return [new BufferedResponse(416, ['Content-Range' => "bytes */{$size}", ...$validators]), 0, null];
        }

        $headers = [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
            ...$validators,
        ];

        if ($range !== null) {
            [$offset, $length] = $range;
            $last = $offset + $length - 1;

            return [new BufferedResponse(206, ['Content-Range' => "bytes {$offset}-{$last}/{$size}", ...$headers]), $length, $offset];
        }

        return [new BufferedResponse(200, $headers), $size, $head->method === 'GET' ? 0 : null];
    }

    /**
     * Whether the file at $path still has the inode, size, modification
     * and change time of $status. A file rewritten in place changes its
     * change time, and one replaced by a rename its inode.
     *
     * @param array{ino: int, size: int, mtime: int, ctime: int} $status
     *
     * @throws \Amp\File\FilesystemException
     */
    public function unchanged(string $path, array $status): bool
    {
        /** @var array{ino: int, size: int, mtime: int, ctime: int}|null $now stat()'s answer */
        $now = $this->files->getStatus($path);

        return $now !== null
            && $now['ino'] === $status['ino']
            && $now['size'] === $status['size']
            && $now['mtime'] === $status['mtime']
            && $now['ctime'] === $status['ctime'];
    }

    /** The value of the longest `APP_STATIC_CACHE_CONTROL` prefix $path starts with. */
    private function cacheControl(string $path): ?string
    {
        foreach ($this->settings->cacheControl as $prefix => $value) {
            if (str_starts_with($path, $prefix)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * `If-None-Match`, when sent, decides alone: any entity tag in its
     * list that matches $etag by weak comparison, or `*`. Otherwise an
     * `If-Modified-Since` date at or after $mtime.
     */
    private function notModified(ParsedHead $head, string $etag, int $mtime): bool
    {
        $match = self::header($head, 'if-none-match');

        if ($match !== null) {
            $opaque = substr($etag, 2);

            foreach (explode(',', $match) as $tag) {
                $tag = trim($tag);

                if ($tag === '*' || $tag === $opaque || $tag === $etag) {
                    return true;
                }
            }

            return false;
        }

        $since = self::date(self::header($head, 'if-modified-since'));

        return $since !== null && $since >= $mtime;
    }

    /**
     * The one byte range `Range` asks for, as offset and length: null to
     * send the whole file, false when it cannot be satisfied.
     *
     * The whole file goes out for a `Range` this server does not take
     * (a malformed value, another unit, several ranges, whitespace) and
     * for an `If-Range` other than the exact `Last-Modified` date. A
     * first byte at or past the end, a last byte before the first, a
     * suffix of zero bytes, or any range of an empty file is `416`. A
     * last byte past the end is the end, and a suffix longer than the
     * file is the whole file.
     *
     * @return array{int, int}|false|null
     */
    private function range(ParsedHead $head, string $modified, int $size): array|false|null
    {
        $range = self::header($head, 'range');

        if ($range === null) {
            return null;
        }

        $condition = self::header($head, 'if-range');

        if ($condition !== null && $condition !== $modified) {
            return null;
        }

        if (preg_match('/^bytes=(\d+)-(\d*)$/D', $range, $bounds) === 1) {
            // Past 18 digits a number may not fit an int, and lies past
            // the end of any file.
            if ($size === 0 || \strlen($bounds[1]) > 18 || (int) $bounds[1] >= $size) {
                return false;
            }

            $first = (int) $bounds[1];
            $last = $bounds[2] === '' || \strlen($bounds[2]) > 18 ? $size - 1 : (int) $bounds[2];

            if ($last < $first) {
                return false;
            }

            return [$first, min($last, $size - 1) - $first + 1];
        }

        if (preg_match('/^bytes=-(\d+)$/D', $range, $bounds) === 1) {
            $suffix = \strlen($bounds[1]) > 18 ? $size : min((int) $bounds[1], $size);

            if ($suffix === 0) {
                return false;
            }

            return [$size - $suffix, $suffix];
        }

        return null;
    }

    private static function header(ParsedHead $head, string $lower): ?string
    {
        $name = $head->headerNames[$lower] ?? null;

        return $name === null ? null : $head->headers[$name][0] ?? null;
    }

    /** The time an IMF-fixdate names, or null for anything else. */
    private static function date(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!' . self::DATE, $value, new DateTimeZone('UTC'));

        if ($date === false || gmdate(self::DATE, $date->getTimestamp()) !== $value) {
            return null;
        }

        return $date->getTimestamp();
    }
}
