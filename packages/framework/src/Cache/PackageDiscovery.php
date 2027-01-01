<?php

declare(strict_types=1);

namespace Kinetis\Cache;

use Kinetis\Cache\Exception\InvalidPackageDirectoryException;

/**
 * Finds installed Composer packages that participate in Kinetis's
 * attribute discovery: the discoverer whose subject is packages, named
 * consistently with RouteDiscovery/CommandDiscovery/McpDiscovery.
 *
 * Participation is purely convention: a package declares, in its own
 * composer.json,
 *
 *     "extra": {
 *         "kinetis": {
 *             "scan": "Vendor\\Package\\Console\\,Vendor\\Package\\Http\\",
 *             "bootstrap": "Vendor\\Package\\PackageBootstrap",
 *             "discovery": "Vendor\\Package\\SomeCacheableRegistry"
 *         }
 *     }
 *
 * and installing it is the entire integration step, with no registration
 * file, no veto list. `scan` is a comma-separated list of PSR-4
 * namespace prefixes offered for discovery (the same comma-separated
 * list shape as ROUTE_DISCOVERY_PATHS and `--queue=high,default`);
 * every attribute Kinetis discovers for application code works on these
 * roots identically. `bootstrap` names a
 * {@see \Kinetis\Container\PackageBootstrapInterface} implementation run
 * ahead of the application's own bootstrap.php. `discovery` names a
 * {@see CacheableDiscoveryInterface} implementation whose own compile-time
 * data gets folded into the shared AOT cache; see
 * {@see PluginDiscovery}. Any other key is read only by the discovery
 * section that asks for it as a directory through {@see directories()}.
 *
 * Reads vendor/composer/installed.json (Composer's own generated record
 * of what is installed, the one place `extra` and each package's
 * autoload map and install path all live together) once per
 * {@see DiscoveryContext}, which owns this inventory; scan roots,
 * bootstrap classes and discovery sections all derive from that one
 * parse, each resolved once. Declared prefixes resolve against the
 * *declaring package's own* PSR-4 map, so this stays a set of targeted
 * lookups: packages without `extra.kinetis` are never touched, and
 * nothing here ever walks vendor/ blindly. In production the resolved
 * result ships inside the AOT cache (see Compiler), so no composer file
 * is read per request at all.
 *
 * A declared prefix that doesn't match the package's own PSR-4 roots is
 * a package-author mistake, surfaced via error_log() and skipped, never
 * fatal for the consuming application (discovery runs before the
 * container is booted, so there is no logger to resolve yet). Each
 * mistake is reported once per inventory.
 *
 * @internal Owned by {@see DiscoveryContext}.
 */
final class PackageDiscovery
{
    /** @var list<array{name: string, path: string, autoload: array<mixed, mixed>, kinetis: array<mixed, mixed>}> */
    private readonly array $participants;

    /** @var ?list<array{prefix: string, directory: string}> */
    private ?array $scanRoots = null;

    /** @var ?list<class-string> */
    private ?array $bootstrapClasses = null;

    /** @var ?list<class-string<CacheableDiscoveryInterface>> */
    private ?array $discoveryClasses = null;

    /** @var array<string, array{package: string, reason: string}> keyed by the declared class */
    private array $skippedDiscovery = [];

    /** @var array<string, array<string, string>> keyed by the extra.kinetis key */
    private array $directories = [];

    public function __construct(string $projectRoot)
    {
        $this->participants = self::participants($projectRoot);
    }

    /**
     * Directory roots offered for discovery by installed packages, as
     * prefix/directory pairs NamespaceScanner can walk.
     *
     * @return list<array{prefix: string, directory: string}>
     */
    public function scanRoots(): array
    {
        return $this->scanRoots ??= $this->resolveScanRoots();
    }

    /**
     * @return list<array{prefix: string, directory: string}>
     */
    private function resolveScanRoots(): array
    {
        $roots = [];

        foreach ($this->participants as $package) {
            $scan = $package['kinetis']['scan'] ?? null;

            if (!is_string($scan) || $scan === '') {
                continue;
            }

            foreach (array_map('trim', explode(',', $scan)) as $prefix) {
                if ($prefix === '') {
                    continue;
                }

                $resolved = self::resolvePrefix($package, $prefix);

                if ($resolved === null) {
                    error_log(
                        "Kinetis\\Cache\\PackageDiscovery: package \"{$package['name']}\" declares scan prefix "
                        . "\"{$prefix}\" in extra.kinetis, but its own autoload.psr-4 map has no matching root; skipped.",
                    );

                    continue;
                }

                $roots[] = $resolved;
            }
        }

        return $roots;
    }

    /**
     * Bootstrap classes declared by installed packages, in Composer's
     * recorded order (dependencies first), each run before the
     * application's own bootstrap.php by RoutesFile::loadBootstrap().
     *
     * @return list<class-string>
     */
    public function bootstrapClasses(): array
    {
        return $this->bootstrapClasses ??= $this->resolveBootstrapClasses();
    }

    /**
     * @return list<class-string>
     */
    private function resolveBootstrapClasses(): array
    {
        $classes = [];

        foreach ($this->participants as $package) {
            $bootstrap = $package['kinetis']['bootstrap'] ?? null;

            if (!is_string($bootstrap) || $bootstrap === '') {
                continue;
            }

            if (!class_exists($bootstrap)) {
                error_log(
                    "Kinetis\\Cache\\PackageDiscovery: package \"{$package['name']}\" declares bootstrap class "
                    . "\"{$bootstrap}\" in extra.kinetis, but no such class is autoloadable; skipped.",
                );

                continue;
            }

            /** @var class-string $bootstrap */
            $classes[] = $bootstrap;
        }

        return $classes;
    }

    /**
     * Classes declared by installed packages implementing
     * {@see CacheableDiscoveryInterface}, in Composer's recorded order:
     * the entire package-side surface of the pluggable AOT-cache
     * mechanism. Everything else (compiling each through
     * {@see DiscoveryContext::compiled()}, writing/loading the shared
     * cache file, binding the reconstructed instance into `AppScope`) is
     * the framework's own job; see {@see PluginDiscovery}.
     *
     * A declared class that doesn't exist, isn't autoloadable, or doesn't
     * implement the interface is a package-author mistake, surfaced via
     * error_log() and skipped, the same tolerance
     * `scanRoots()`/`bootstrapClasses()` already give their own malformed
     * declarations. The skip is remembered, so a section that reads the
     * skipped class fails naming the package that declared it and which
     * of the two mistakes it was.
     *
     * @return list<class-string<CacheableDiscoveryInterface>>
     */
    public function discoveryClasses(): array
    {
        return $this->discoveryClasses ??= $this->resolveDiscoveryClasses();
    }

    /**
     * The package whose `discovery` declaration named $class and was
     * skipped by discoveryClasses(), with the reason, or null when no
     * package declared it.
     *
     * @return ?array{package: string, reason: string}
     */
    public function skippedDiscoveryDeclaration(string $class): ?array
    {
        $this->discoveryClasses();

        return $this->skippedDiscovery[$class] ?? null;
    }

    /**
     * @return list<class-string<CacheableDiscoveryInterface>>
     */
    private function resolveDiscoveryClasses(): array
    {
        $classes = [];

        foreach ($this->participants as $package) {
            $discovery = $package['kinetis']['discovery'] ?? null;

            if (!is_string($discovery) || $discovery === '') {
                continue;
            }

            if (!class_exists($discovery)) {
                $this->skippedDiscovery[$discovery] = [
                    'package' => $package['name'],
                    'reason' => 'no such class is autoloadable',
                ];

                error_log(
                    "Kinetis\\Cache\\PackageDiscovery: package \"{$package['name']}\" declares discovery class "
                    . "\"{$discovery}\" in extra.kinetis, but no such class is autoloadable; skipped.",
                );

                continue;
            }

            if (!is_a($discovery, CacheableDiscoveryInterface::class, true)) {
                $this->skippedDiscovery[$discovery] = [
                    'package' => $package['name'],
                    'reason' => 'it does not implement CacheableDiscoveryInterface',
                ];

                error_log(
                    "Kinetis\\Cache\\PackageDiscovery: package \"{$package['name']}\" declares discovery class "
                    . "\"{$discovery}\" in extra.kinetis, but it does not implement CacheableDiscoveryInterface; skipped.",
                );

                continue;
            }

            /** @var class-string<CacheableDiscoveryInterface> $discovery */
            $classes[] = $discovery;
        }

        return $classes;
    }

    /**
     * The directory each installed package declares under
     * `extra.kinetis.{$key}`, by package name, sorted by name so the
     * result does not depend on Composer's install order.
     *
     * Unlike `scan`, `bootstrap` and `discovery`, a malformed declaration
     * is not skipped: the section reading the key would silently compile
     * without the package's files, so it fails the compile instead.
     *
     * @return array<string, string> package name => absolute directory
     * @throws InvalidPackageDirectoryException when a declaration is not a
     *     non-empty relative path to an existing directory inside the
     *     package's install path
     */
    public function directories(string $key): array
    {
        if (array_key_exists($key, $this->directories)) {
            return $this->directories[$key];
        }

        $directories = [];

        foreach ($this->participants as $package) {
            if (array_key_exists($key, $package['kinetis'])) {
                $directories[$package['name']] = self::declaredDirectory($package, $key, $package['kinetis'][$key]);
            }
        }

        ksort($directories, SORT_STRING);

        return $this->directories[$key] = $directories;
    }

    /**
     * @param array{name: string, path: string, autoload: array<mixed, mixed>, kinetis: array<mixed, mixed>} $package
     */
    private static function declaredDirectory(array $package, string $key, mixed $value): string
    {
        $invalid = static fn (string $reason): InvalidPackageDirectoryException
            => InvalidPackageDirectoryException::declaration($package['name'], $key, $value, $reason);

        if (!is_string($value) || $value === '') {
            throw $invalid('is not a non-empty string');
        }

        if (str_starts_with($value, '/') || str_starts_with($value, '\\') || preg_match('/^[A-Za-z]:/', $value) === 1) {
            throw $invalid('is an absolute path');
        }

        $root = realpath($package['path']);

        if ($root === false) {
            throw $invalid("cannot be resolved: the package's install path {$package['path']} does not exist");
        }

        $directory = realpath("{$root}/{$value}");

        if ($directory === false || !is_dir($directory)) {
            throw $invalid('is not an existing directory');
        }

        if ($directory !== $root && !str_starts_with($directory, $root . DIRECTORY_SEPARATOR)) {
            throw $invalid("resolves to {$directory}, outside the package");
        }

        return $directory;
    }

    /**
     * @return list<array{name: string, path: string, autoload: array<mixed, mixed>, kinetis: array<mixed, mixed>}>
     */
    private static function participants(string $projectRoot): array
    {
        $installedJsonPath = $projectRoot . '/vendor/composer/installed.json';

        if (!is_file($installedJsonPath)) {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($installedJsonPath), associative: true);
        $packages = is_array($decoded) ? ($decoded['packages'] ?? null) : null;

        if (!is_array($packages)) {
            return [];
        }

        $participants = [];

        foreach ($packages as $package) {
            if (!is_array($package)) {
                continue;
            }

            $extra = $package['extra'] ?? null;
            $kinetis = is_array($extra) ? $extra['kinetis'] ?? null : null;
            $name = $package['name'] ?? null;
            $installPath = $package['install-path'] ?? null;

            if (!is_array($kinetis) || !is_string($name) || !is_string($installPath)) {
                continue;
            }

            $autoload = $package['autoload'] ?? null;
            $psr4 = is_array($autoload) ? $autoload['psr-4'] ?? null : null;

            $participants[] = [
                'name' => $name,
                // install-path is relative to vendor/composer/.
                'path' => $projectRoot . '/vendor/composer/' . $installPath,
                'autoload' => is_array($psr4) ? $psr4 : [],
                'kinetis' => $kinetis,
            ];
        }

        return $participants;
    }

    /**
     * A declared prefix may equal a registered PSR-4 prefix or extend one
     * (a package registering "Vendor\Pkg\" => "src/" can offer
     * "Vendor\Pkg\Console\" for scanning); the remainder maps onto a
     * subdirectory the same way PSR-4 itself does.
     *
     * @param array{name: string, path: string, autoload: array<mixed, mixed>, kinetis: array<mixed, mixed>} $package
     * @return array{prefix: string, directory: string}|null
     */
    private static function resolvePrefix(array $package, string $prefix): ?array
    {
        $normalized = rtrim($prefix, '\\') . '\\';

        foreach ($package['autoload'] as $registeredPrefix => $directories) {
            if (!is_string($registeredPrefix) || !str_starts_with($normalized, $registeredPrefix)) {
                continue;
            }

            $remainder = substr($normalized, strlen($registeredPrefix));
            $resolved = self::resolveAgainstDirectories($package['path'], $directories, $remainder);

            if ($resolved !== null) {
                return ['prefix' => $normalized, 'directory' => $resolved];
            }
        }

        return null;
    }

    /**
     * The remainder of a declared prefix beyond the registered one maps
     * onto a subdirectory of each registered base directory; the first
     * one that exists on disk wins.
     */
    private static function resolveAgainstDirectories(string $packagePath, mixed $directories, string $remainder): ?string
    {
        $subPath = str_replace('\\', '/', rtrim($remainder, '\\'));

        foreach ((is_array($directories) ? $directories : [$directories]) as $directory) {
            if (!is_string($directory)) {
                continue;
            }

            $base = rtrim($packagePath . '/' . trim($directory, '/'), '/');
            $resolved = $subPath === '' ? $base : $base . '/' . $subPath;

            if (is_dir($resolved)) {
                return $resolved;
            }
        }

        return null;
    }
}
