<?php

declare(strict_types=1);

/**
 * Generates each packages/<name>/composer.json from the one canonical
 * packages.manifest.json (see CLAUDE.md and tools/README.md for the
 * full flow). Usages:
 *
 *   php tools/generate-composer.php            Write every package's
 *                                               composer.json (dev-mode:
 *                                               path repos, dev-main).
 *   php tools/generate-composer.php --check     Regenerate in memory,
 *                                               diff against what's
 *                                               committed, never write.
 *                                               Exit 1 if anything's
 *                                               stale.
 *   php tools/generate-composer.php --bump=<key>[,<key>,...]|all
 *       --minor|--patch                         Move one or more
 *                                               packages' version field
 *                                               one step: nothing else
 *                                               in the manifest changes.
 *   php tools/generate-composer.php --set-version=<key>=<version>
 *                                               The same move, written
 *                                               as an explicit target
 *                                               rather than a size.
 *   php tools/generate-composer.php --release=<key>[,<key>,...]
 *                                               Print each package's
 *                                               release-mode composer.json
 *                                               (real sibling ^X.Y.Z
 *                                               constraints, no
 *                                               repositories key) to
 *                                               stdout, never writes.
 *   php tools/generate-composer.php --release-write=<key>[,<key>,...]
 *                                               Same content as
 *                                               --release, written to
 *                                               packages/<key>/composer.json
 *                                               instead of printed.
 *
 * Both version modes obey tools/version-policy.php, the same policy
 * validate-manifest.php checks a push against: there is no mode here
 * that writes a version the validator would then reject.
 *
 * Never runs `composer` itself (see tools/README.md for the full
 * edit-manifest -> regenerate -> composer update -> commit flow).
 */

require_once __DIR__ . '/version-policy.php';

const PROJECT_ROOT = __DIR__ . '/..';
const MANIFEST_PATH = PROJECT_ROOT . '/packages.manifest.json';

function packageDirectory(string $key, ?string $projectRoot = null): string
{
    return ($projectRoot ?? PROJECT_ROOT) . "/packages/{$key}";
}

function composerJsonPath(string $key, ?string $projectRoot = null): string
{
    return packageDirectory($key, $projectRoot) . '/composer.json';
}

/**
 * Reads the manifest far enough to index into it safely: an object of
 * defaults and an object of package entries. A field of an entry is
 * checked where it is read, by the manifest*() readers below; the
 * rules on what it may hold (its siblings, its version, its paths) are
 * validate-manifest.php's manifest-schema check, which runs on every PR
 * and before every release.
 *
 * @return array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>}
 */
function loadManifest(?string $path = null): array
{
    $file = $path ?? MANIFEST_PATH;
    $json = @file_get_contents($file);

    if ($json === false) {
        fwrite(STDERR, "Could not read {$file}\n");
        exit(1);
    }

    try {
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "{$file} is not valid JSON: {$e->getMessage()}\n");
        exit(1);
    }

    if (!is_array($manifest) || !isset($manifest['defaults'], $manifest['packages'])
        || !is_array($manifest['defaults']) || !is_array($manifest['packages'])) {
        fwrite(STDERR, "{$file} needs a 'defaults' object and a 'packages' object\n");
        exit(1);
    }

    $packages = [];

    foreach ($manifest['packages'] as $key => $pkg) {
        if (!is_string($key) || !is_array($pkg)) {
            fwrite(STDERR, "{$file}: {$key}: entry is not an object\n");
            exit(1);
        }

        $packages[$key] = $pkg;
    }

    $manifest['packages'] = $packages;

    return $manifest;
}

/**
 * The manifest*() readers narrow one field of a manifest object to the
 * type its reader needs, and throw InvalidArgumentException naming the
 * field when it holds anything else. checkManifestSchema() reports the
 * message as a schema problem; the generator stops on it.
 *
 * @param array<array-key, mixed> $subject
 */
function manifestString(array $subject, string $field, string $label): string
{
    return manifestOptionalString($subject, $field, $label)
        ?? throw new InvalidArgumentException("{$label}: '{$field}' must be a string");
}

/**
 * Absent answers null.
 *
 * @param array<array-key, mixed> $subject
 */
function manifestOptionalString(array $subject, string $field, string $label): ?string
{
    $value = $subject[$field] ?? null;

    if ($value !== null && !is_string($value)) {
        throw new InvalidArgumentException("{$label}: '{$field}' must be a string");
    }

    return $value;
}

/** @param array<array-key, mixed> $subject */
function manifestBool(array $subject, string $field, string $label): bool
{
    $value = $subject[$field] ?? null;

    return is_bool($value) ? $value : throw new InvalidArgumentException("{$label}: '{$field}' must be true or false");
}

/**
 * Absent answers []; a null is the wrong type rather than absent.
 *
 * @param array<array-key, mixed> $subject
 * @return array<string, string>
 */
function manifestConstraints(array $subject, string $field, string $label): array
{
    $value = array_key_exists($field, $subject) ? $subject[$field] : [];

    if (!is_array($value)) {
        throw new InvalidArgumentException("{$label}: '{$field}' must be an object of package name => string");
    }

    $constraints = [];

    foreach ($value as $name => $constraint) {
        if (!is_string($name) || !is_string($constraint)) {
            throw new InvalidArgumentException("{$label}: '{$field}' must be an object of package name => string");
        }

        $constraints[$name] = $constraint;
    }

    return $constraints;
}

/**
 * Absent answers []; a null is the wrong type rather than absent.
 *
 * @param array<array-key, mixed> $subject
 * @return list<string>
 */
function manifestStrings(array $subject, string $field, string $label): array
{
    $value = array_key_exists($field, $subject) ? $subject[$field] : [];

    if (!is_array($value) || !array_is_list($value)) {
        throw new InvalidArgumentException("{$label}: '{$field}' must be a list of strings");
    }

    $strings = [];

    foreach ($value as $item) {
        $strings[] = is_string($item) ? $item : throw new InvalidArgumentException("{$label}: '{$field}' must be a list of strings");
    }

    return $strings;
}

/**
 * Absent answers []; a null is the wrong type rather than absent. A
 * JSON object and a JSON array both decode to an array.
 *
 * @param array<array-key, mixed> $subject
 * @return array<array-key, mixed>
 */
function manifestArray(array $subject, string $field, string $label): array
{
    $value = array_key_exists($field, $subject) ? $subject[$field] : [];

    return is_array($value) ? $value : throw new InvalidArgumentException("{$label}: '{$field}' must be an object or a list");
}

/**
 * Writes a generated file, reporting the reason rather than leaving a
 * silent short write behind. Generated files are small and rewritten
 * whole; a partial one is caught by the next --check run.
 */
function writeGeneratedFile(string $path, string $content): bool
{
    if (@file_put_contents($path, $content) === strlen($content)) {
        return true;
    }

    fwrite(STDERR, "Could not write {$path}\n");

    return false;
}

/**
 * The sibling constraint a release ships with: a caret on the exact
 * version being released alongside it, patch included. `^1.19` would
 * admit 1.19.0, which is not a version this package was ever built
 * against; a patch release can add public API, so the difference is
 * real rather than pedantic. The upper bound is unchanged, so nobody's
 * upgrade path narrows; only the floor becomes true.
 */
function siblingConstraint(string $version): string
{
    $v = parseVersion($version);

    if ($v === null) {
        throw new InvalidArgumentException("Not a canonical X.Y.Z version: {$version}");
    }

    return "^{$v['major']}.{$v['minor']}.{$v['patch']}";
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @return array{
 *     name: string,
 *     description: string,
 *     type: string,
 *     license: string,
 *     authors: array<array-key, mixed>,
 *     require: array<string, string>,
 *     require-dev: array<string, string>,
 *     suggest?: array<string, string>,
 *     conflict?: array<string, string>,
 *     replace?: array<string, string>,
 *     autoload: array{psr-4: array<string, 'src/'>, files?: list<string>},
 *     autoload-dev?: array{psr-4: array<string, 'tests/'>},
 *     bin?: list<string>,
 *     extra?: array{kinetis: object},
 *     repositories?: list<array{type: 'path', url: string}>,
 *     config: array{sort-packages: true, allow-plugins?: array{'infection/extension-installer': true}},
 *     minimum-stability: string,
 *     prefer-stable: bool,
 * }
 * @throws InvalidArgumentException when $key names no package, or a field the composer.json is built from holds the wrong type
 */
function assembleComposerJson(string $key, array $manifest, bool $release = false): array
{
    $pkg = $manifest['packages'][$key] ?? throw new InvalidArgumentException("Unknown package: {$key}");
    $defaults = $manifest['defaults'];
    $requiresSiblings = manifestStrings($pkg, 'requires', $key);
    $requiresDevSiblings = manifestStrings($pkg, 'requiresDev', $key);

    // Dev mode: every sibling is "dev-main", resolved via a path repo.
    // Release mode: every sibling resolves to a real ^X.Y.Z constraint,
    // read from that sibling's own *current* version in the manifest,
    // not whether it's also releasing this round. No repositories key
    // at all, since there's nothing local to point at once this ships
    // to its own standalone repo.
    $siblingConstraint = $release
        ? static fn (string $sibling): string => siblingConstraint(manifestString(
            $manifest['packages'][$sibling] ?? throw new InvalidArgumentException("{$key}: requires {$sibling}, which is not a manifest package"),
            'version',
            $sibling,
        ))
        : static fn (string $sibling): string => 'dev-main';

    $require = ['php' => manifestOptionalString($pkg, 'php', $key) ?? manifestString($defaults, 'phpVersion', 'defaults')];

    foreach ($requiresSiblings as $sibling) {
        $require["kinetis/{$sibling}"] = $siblingConstraint($sibling);
    }

    foreach (manifestConstraints($pkg, 'require', $key) as $name => $version) {
        $require[$name] = $version;
    }

    $requireDev = [];

    foreach ($requiresDevSiblings as $sibling) {
        $requireDev["kinetis/{$sibling}"] = $siblingConstraint($sibling);
    }

    if (array_key_exists('requireDevOverride', $pkg)) {
        $requireDev = [...$requireDev, ...manifestConstraints($pkg, 'requireDevOverride', $key)];
    } else {
        $requireDev = [
            ...$requireDev,
            ...manifestConstraints($defaults, 'requireDev', 'defaults'),
            ...manifestConstraints($pkg, 'requireDevExtra', $key),
        ];
    }

    ksort($requireDev, SORT_STRING);

    $out = [
        'name' => manifestString($pkg, 'name', $key),
        'description' => manifestString($pkg, 'description', $key),
        'type' => manifestOptionalString($pkg, 'type', $key) ?? manifestString($defaults, 'type', 'defaults'),
        'license' => manifestString($defaults, 'license', 'defaults'),
        'authors' => manifestArray($defaults, 'authors', 'defaults'),
        'require' => $require,
        'require-dev' => $requireDev,
    ];

    foreach (['suggest', 'conflict', 'replace'] as $field) {
        $constraints = manifestConstraints($pkg, $field, $key);

        if ($constraints !== []) {
            $out[$field] = $constraints;
        }
    }

    $autoload = ['psr-4' => [manifestString($pkg, 'namespace', $key) => 'src/']];
    $autoloadFiles = manifestStrings($pkg, 'autoloadFiles', $key);

    if ($autoloadFiles !== []) {
        $autoload['files'] = $autoloadFiles;
    }

    $out['autoload'] = $autoload;
    $testNamespace = manifestOptionalString($pkg, 'testNamespace', $key);

    if ($testNamespace !== null && $testNamespace !== '') {
        $out['autoload-dev'] = ['psr-4' => [$testNamespace => 'tests/']];
    }

    $bin = manifestStrings($pkg, 'bin', $key);

    if ($bin !== []) {
        $out['bin'] = $bin;
    }

    // Every library package carries extra.kinetis: the marker (and,
    // where declared, scan roots / bootstrap class) the framework's
    // PackageDiscovery reads from installed.json. An empty object means
    // "member of the ecosystem, nothing to register yet".
    if (\array_key_exists('kinetis', $pkg)) {
        $out['extra'] = ['kinetis' => (object) manifestArray($pkg, 'kinetis', $key)];
    }

    if (!$release) {
        // repositories: requiresDev siblings first, then requires
        // siblings, the order every real composer.json carries,
        // including the one package (aws-sigv4) with both kinds
        // present at once.
        $repoSiblings = [...$requiresDevSiblings, ...$requiresSiblings];

        if ($repoSiblings !== []) {
            $out['repositories'] = array_map(
                static fn (string $sibling): array => ['type' => 'path', 'url' => "../{$sibling}"],
                $repoSiblings,
            );
        }
    }

    $config = ['sort-packages' => true];

    if (array_key_exists('infection/infection', $requireDev)) {
        $config['allow-plugins'] = ['infection/extension-installer' => true];
    }

    $out['config'] = $config;
    $out['minimum-stability'] = manifestString($defaults, 'minimumStability', 'defaults');
    $out['prefer-stable'] = manifestBool($defaults, 'preferStable', 'defaults');

    return $out;
}

/** @param array<string, mixed> $data */
function encodeComposerJson(array $data): string
{
    return json_encode(
        $data,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) . "\n";
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @return array<string, string> package key => generated dev-mode composer.json content
 */
function generateAll(array $manifest): array
{
    $generated = [];

    foreach (array_keys($manifest['packages']) as $key) {
        $generated[$key] = encodeComposerJson(assembleComposerJson($key, $manifest, release: false));
    }

    return $generated;
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @param list<string> $keys
 * @return array<string, string> package key => generated release-mode composer.json content
 */
function generateRelease(array $manifest, array $keys): array
{
    $generated = [];

    foreach ($keys as $key) {
        $generated[$key] = encodeComposerJson(assembleComposerJson($key, $manifest, release: true));
    }

    return $generated;
}

/** @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest */
function runWrite(array $manifest): int
{
    foreach (generateAll($manifest) as $key => $content) {
        if (!writeGeneratedFile(composerJsonPath($key), $content)) {
            return 1;
        }

        echo "wrote packages/{$key}/composer.json\n";
    }

    return 0;
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @return list<string>
 * @psalm-taint-escape input every returned key names a package in the manifest
 */
function parseKeys(array $manifest, string $keysArg): array
{
    $keys = explode(',', $keysArg);

    foreach ($keys as $key) {
        if (!isset($manifest['packages'][$key])) {
            fwrite(STDERR, "Unknown package: {$key}\n");

            return [];
        }
    }

    return $keys;
}

/**
 * Writes each given package's release-mode composer.json to disk (real
 * ^X.Y.Z sibling constraints, no repositories key), the counterpart to
 * runRelease()'s stdout preview. $projectRoot is injectable for testing
 * against a temp directory rather than this repo's own tree.
 *
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 */
function runReleaseWrite(array $manifest, string $keysArg, ?string $projectRoot = null): int
{
    $keys = parseKeys($manifest, $keysArg);

    if ($keys === []) {
        return 1;
    }

    foreach (generateRelease($manifest, $keys) as $key => $content) {
        if (!writeGeneratedFile(composerJsonPath($key, $projectRoot), $content)) {
            return 1;
        }

        echo "wrote release-mode packages/{$key}/composer.json\n";
    }

    return 0;
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @return list<string> package keys whose committed composer.json doesn't match the manifest
 */
function findStalePackages(array $manifest, ?string $projectRoot = null): array
{
    $stale = [];

    foreach (generateAll($manifest) as $key => $content) {
        $path = composerJsonPath($key, $projectRoot);
        $current = is_file($path) ? file_get_contents($path) : null;

        if ($current !== $content) {
            $stale[] = $key;
        }
    }

    return $stale;
}

/** @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest */
function runCheck(array $manifest): int
{
    $stale = findStalePackages($manifest);

    if ($stale === []) {
        echo 'All ' . count($manifest['packages']) . " packages match the manifest.\n";

        return 0;
    }

    fwrite(STDERR, 'Stale composer.json for: ' . implode(', ', $stale) . "\n");
    fwrite(STDERR, "Run: php tools/generate-composer.php\n");

    return 1;
}

/**
 * The whole invocation, checked before any of it runs.
 *
 * Every mode below writes a file, so an argument list that could mean
 * two things is rejected rather than resolved by whichever branch
 * happens to be tested first.
 *
 * @param list<string> $args
 * @return array{
 *     mode: 'write'|'check'|'version'|'release'|'release-write',
 *     bump: ?string,
 *     size: ?string,
 *     setVersions: array<string, string>,
 *     keys: ?string,
 *     problems: list<string>,
 * }
 */
function parseGeneratorArguments(array $args): array
{
    $bump = null;
    $size = null;
    $setVersions = [];
    $keys = null;
    $modes = [];
    $problems = [];

    foreach ($args as $arg) {
        if ($arg === '--check') {
            $modes['check'] = true;
        } elseif ($arg === '--minor' || $arg === '--patch') {
            if ($size !== null && $size !== substr($arg, 2)) {
                $problems[] = 'Pick one of --minor or --patch, not both.';
            }

            $size = substr($arg, 2);
        } elseif (str_starts_with($arg, '--bump=')) {
            if ($bump !== null) {
                $problems[] = '--bump is given more than once.';
            }

            $bump = substr($arg, strlen('--bump='));
            $modes['version'] = true;
        } elseif (str_starts_with($arg, '--set-version=')) {
            $modes['version'] = true;
            $assignment = substr($arg, strlen('--set-version='));

            if (!str_contains($assignment, '=')) {
                $problems[] = "--set-version needs <key>=<version>, got '{$assignment}'";

                continue;
            }

            [$key, $version] = explode('=', $assignment, 2);

            if (array_key_exists($key, $setVersions)) {
                $problems[] = "--set-version names {$key} more than once.";

                continue;
            }

            $setVersions[$key] = $version;
        } elseif (str_starts_with($arg, '--release=')) {
            $keys = substr($arg, strlen('--release='));
            $modes['release'] = true;
        } elseif (str_starts_with($arg, '--release-write=')) {
            $keys = substr($arg, strlen('--release-write='));
            $modes['release-write'] = true;
        } else {
            $problems[] = "Unknown option: {$arg}";
        }
    }

    if ($size !== null && $bump === null) {
        $problems[] = "--{$size} sizes a --bump, which this invocation doesn't have.";
    }

    if ($bump !== null && $size === null) {
        $problems[] = '--bump requires --minor or --patch.';
    }

    if (count($modes) > 1) {
        $named = array_keys($modes);
        sort($named);
        $problems[] = 'These modes cannot run together: ' . implode(', ', $named) . '.';
    }

    return [
        'mode' => array_key_first($modes) ?? 'write',
        'bump' => $bump,
        'size' => $size,
        'setVersions' => $setVersions,
        'keys' => $keys,
        'problems' => array_values(array_unique($problems)),
    ];
}

/**
 * The version each named package is asked to move to, checked against
 * the shared policy before any of them is applied, so a rejected key
 * leaves the manifest whole rather than half-bumped.
 *
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @param array{bump: ?string, size: ?string, setVersions: array<string, string>} $parsed
 * @return array{versions: array<string, string>, problems: list<string>}
 */
function planVersionMoves(array $manifest, array $parsed): array
{
    $targets = [];
    $problems = [];

    foreach ($parsed['setVersions'] as $key => $version) {
        $targets[$key] = $version;
    }

    if ($parsed['bump'] !== null && $parsed['size'] !== null) {
        $keys = $parsed['bump'] === 'all' ? array_keys($manifest['packages']) : explode(',', $parsed['bump']);

        foreach ($keys as $key) {
            if (isset($targets[$key])) {
                $problems[] = "{$key}: --bump and --set-version both name it; pick one";

                continue;
            }

            if (!isset($manifest['packages'][$key])) {
                $problems[] = "Unknown package: {$key}";

                continue;
            }

            $current = manifestString($manifest['packages'][$key], 'version', $key);

            if (parseVersion($current) === null) {
                $problems[] = "{$key}: current version '{$current}' is not a canonical X.Y.Z version";

                continue;
            }

            $targets[$key] = nextVersion($current, $parsed['size']);
        }
    }

    $versions = [];

    foreach ($targets as $key => $target) {
        if (!isset($manifest['packages'][$key])) {
            $problems[] = "Unknown package: {$key}";

            continue;
        }

        $problem = versionTransitionProblem(manifestString($manifest['packages'][$key], 'version', $key), $target);

        if ($problem !== null) {
            $problems[] = "{$key}: {$problem}";

            continue;
        }

        $versions[$key] = $target;
    }

    return ['versions' => $versions, 'problems' => $problems];
}

/**
 * @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest
 * @param array{bump: ?string, size: ?string, setVersions: array<string, string>} $parsed
 * @psalm-cli-only
 */
function runBump(array $manifest, array $parsed): int
{
    $plan = planVersionMoves($manifest, $parsed);

    if ($plan['problems'] !== []) {
        foreach ($plan['problems'] as $problem) {
            fwrite(STDERR, "{$problem}\n");
        }

        return 1;
    }

    if ($plan['versions'] === []) {
        fwrite(STDERR, "Usage: --bump=<key>[,<key>,...]|all --minor|--patch\n");
        fwrite(STDERR, "   or: --set-version=<key>=<version>\n");

        return 1;
    }

    $moves = [];

    foreach ($plan['versions'] as $key => $version) {
        // @phpstan-ignore offsetAccess.notFound (planVersionMoves() answers a version only for a key it found in the manifest)
        $moves[] = "{$key}: " . manifestString($manifest['packages'][$key], 'version', $key) . " -> {$version}";
        $manifest['packages'][$key]['version'] = $version;
    }

    if (!writeGeneratedFile(MANIFEST_PATH, encodeComposerJson($manifest))) {
        return 1;
    }

    foreach ($moves as $move) {
        echo "{$move}\n";
    }

    echo 'Wrote ' . MANIFEST_PATH . "\n";

    return 0;
}

/** @param array{defaults: array<array-key, mixed>, packages: array<string, array<array-key, mixed>>} $manifest */
function runRelease(array $manifest, string $keysArg): int
{
    $keys = parseKeys($manifest, $keysArg);

    if ($keys === []) {
        return 1;
    }

    foreach (generateRelease($manifest, $keys) as $key => $content) {
        echo "===== {$key} =====\n";
        echo $content;
    }

    return 0;
}

/**
 * @param list<string> $argv
 * @psalm-cli-only
 */
function generatorMain(array $argv): int
{
    $parsed = parseGeneratorArguments(array_slice($argv, 1));

    if ($parsed['problems'] !== []) {
        foreach ($parsed['problems'] as $problem) {
            fwrite(STDERR, "{$problem}\n");
        }

        return 1;
    }

    $manifest = loadManifest();

    try {
        return match ($parsed['mode']) {
            'check' => runCheck($manifest),
            'version' => runBump($manifest, $parsed),
            'release' => runRelease($manifest, (string) $parsed['keys']),
            'release-write' => runReleaseWrite($manifest, (string) $parsed['keys']),
            'write' => runWrite($manifest),
        };
    } catch (InvalidArgumentException $e) {
        // A manifest field of the wrong type, named by its reader.
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }
}

// get_included_files()[0] is the entry-point script whether or not $argv
// is populated, which realpath($argv[0]) is not: PHPUnit's own CLI
// invocation leaves $argv unset.
if (PHP_SAPI === 'cli' && current(get_included_files()) === __FILE__) {
    exit(generatorMain($argv ?? []));
}
