<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use InvalidArgumentException;
use Kinetis\Config\Config;

/**
 * The static file settings, read and checked in the supervisor before it
 * forks, so a bad value stops the start rather than every server
 * process: `APP_STATIC_ROOT`, the document root, and
 * `APP_STATIC_CACHE_CONTROL`, the `Cache-Control` value per path prefix.
 *
 * @internal
 */
final readonly class StaticFileSettings
{
    /**
     * @param string $root the document root, resolved and without a
     *     trailing slash
     * @param array<string, string> $cacheControl path prefix => the
     *     `Cache-Control` value, longest prefix first
     */
    private function __construct(
        public string $root,
        public array $cacheControl,
    ) {}

    /**
     * Null when `APP_STATIC_ROOT` is empty or unset: no request is served
     * from the filesystem.
     *
     * @throws InvalidArgumentException naming the setting at fault
     */
    public static function fromConfig(Config $config, string $projectRoot): ?self
    {
        $root = $config->get('APP_STATIC_ROOT') ?? '';

        if ($root === '') {
            return null;
        }

        $path = $root[0] === '/' ? $root : rtrim($projectRoot, '/') . '/' . $root;
        $resolved = realpath($path);

        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException("APP_STATIC_ROOT must name a readable directory, got {$root}.");
        }

        $settings = new self(rtrim($resolved, '/'), self::cacheControl($config->get('APP_STATIC_CACHE_CONTROL') ?? ''));

        if (!\extension_loaded('eio')) {
            throw new InvalidArgumentException('APP_STATIC_ROOT needs ext-eio, which reads files without blocking the event loop; install it with `pie install osmanov/pecl-eio`.');
        }

        return $settings;
    }

    /**
     * Parses `prefix=value` rules separated by `;`.
     *
     * @return array<string, string> longest prefix first
     *
     * @throws InvalidArgumentException
     */
    private static function cacheControl(string $setting): array
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $setting) === 1) {
            throw new InvalidArgumentException('APP_STATIC_CACHE_CONTROL must not contain a control character.');
        }

        $rules = [];

        foreach ($setting === '' ? [] : explode(';', $setting) as $rule) {
            $equals = strpos($rule, '=');
            $prefix = $equals === false ? '' : trim(substr($rule, 0, $equals));
            $value = $equals === false ? '' : trim(substr($rule, $equals + 1));

            if (!str_starts_with($prefix, '/') || $value === '') {
                throw new InvalidArgumentException("APP_STATIC_CACHE_CONTROL rules must read `/prefix=value`, got `{$rule}`.");
            }

            if (isset($rules[$prefix])) {
                throw new InvalidArgumentException("APP_STATIC_CACHE_CONTROL names the prefix {$prefix} twice.");
            }

            $rules[$prefix] = $value;
        }

        uksort($rules, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $rules;
    }
}
