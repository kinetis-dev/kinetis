<?php

declare(strict_types=1);

/**
 * Checks docs/_extra/catalogue.json, the page list kinetis/mcp-docs
 * serves. The documentation build copies `_extra/` verbatim, so the same
 * file is published beside the pages, and mcp-docs reads it from the
 * monorepo at the release tag of the package that owns it.
 *
 * Usage: php tools/validate-docs-catalogue.php
 *
 * The catalogue is `{"version": 1, "pages": [...]}`, each page exactly
 * `path`, `title`, `description` and `package`, all non-empty strings.
 * A path is a `.md` file relative to `docs/` that exists, and appears
 * once. A package is a manifest package name: it decides which installed
 * version pins the page. Every top-level `docs/*.md` page is listed, so a
 * page added without an entry fails here rather than staying invisible
 * to agents.
 */

require_once __DIR__ . '/generate-composer.php';

const DOCS_CATALOGUE_PATH = PROJECT_ROOT . '/docs/_extra/catalogue.json';
const DOCS_CATALOGUE_VERSION = 1;
const DOCS_CATALOGUE_PAGE_KEYS = ['path', 'title', 'description', 'package'];

/**
 * @param list<string> $packageNames every manifest package's Composer name
 * @return list<string> problems, empty when the catalogue is valid
 */
function docsCatalogueProblems(mixed $catalogue, string $docsDirectory, array $packageNames): array
{
    if (!is_array($catalogue) || array_is_list($catalogue)) {
        return ['The catalogue must be a JSON object.'];
    }

    $problems = [];
    $unknown = array_diff(array_keys($catalogue), ['version', 'pages']);

    if ($unknown !== []) {
        $problems[] = 'Unknown top-level key(s): ' . implode(', ', $unknown) . '.';
    }

    if (($catalogue['version'] ?? null) !== DOCS_CATALOGUE_VERSION) {
        $problems[] = '"version" must be ' . DOCS_CATALOGUE_VERSION . '.';
    }

    $pages = $catalogue['pages'] ?? null;

    if (!is_array($pages) || !array_is_list($pages) || $pages === []) {
        return [...$problems, '"pages" must be a non-empty list.'];
    }

    $seen = [];
    $listed = [];

    foreach ($pages as $index => $page) {
        $label = "pages[{$index}]";

        if (!is_array($page) || array_is_list($page)) {
            $problems[] = "{$label} must be an object.";

            continue;
        }

        if (is_string($page['path'] ?? null)) {
            $listed[$page['path']] = true;
        }

        $keys = array_keys($page);
        sort($keys);
        $expected = DOCS_CATALOGUE_PAGE_KEYS;
        sort($expected);

        if ($keys !== $expected) {
            $problems[] = "{$label} must carry exactly " . implode(', ', DOCS_CATALOGUE_PAGE_KEYS) . '.';

            continue;
        }

        $fields = [];

        foreach (DOCS_CATALOGUE_PAGE_KEYS as $key) {
            $value = $page[$key] ?? null;

            if (!is_string($value) || trim($value) === '') {
                $problems[] = "{$label}.{$key} must be a non-empty string.";

                continue 2;
            }

            $fields[$key] = $value;
        }

        ['path' => $path, 'package' => $package] = $fields;
        $label = "pages[{$index}] ({$path})";

        if (preg_match('#^[a-z0-9][a-z0-9-]*(?:/[a-z0-9][a-z0-9-]*)*\.md$#', $path) !== 1) {
            $problems[] = "{$label}: a path is a relative .md path of lowercase segments.";
        } elseif (!is_file("{$docsDirectory}/{$path}")) {
            $problems[] = "{$label}: no such page under docs/.";
        }

        if (isset($seen[$path])) {
            $problems[] = "{$label}: listed more than once.";
        }

        $seen[$path] = true;

        if (!in_array($package, $packageNames, true)) {
            $problems[] = "{$label}: {$package} is not a package in packages.manifest.json.";
        }
    }

    $pages = glob("{$docsDirectory}/*.md");

    foreach ($pages === false ? [] : $pages as $file) {
        if (!isset($listed[basename($file)])) {
            $problems[] = 'docs/' . basename($file) . ' is not in the catalogue.';
        }
    }

    return $problems;
}

function docsCatalogueMain(): int
{
    $json = @file_get_contents(DOCS_CATALOGUE_PATH);

    if ($json === false) {
        fwrite(STDERR, 'Could not read ' . DOCS_CATALOGUE_PATH . "\n");

        return 1;
    }

    try {
        $catalogue = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "docs/_extra/catalogue.json is not valid JSON: {$e->getMessage()}\n");

        return 1;
    }

    $names = [];

    foreach (loadManifest()['packages'] as $package) {
        $name = $package['name'] ?? null;

        if (is_string($name)) {
            $names[] = $name;
        }
    }

    $problems = docsCatalogueProblems($catalogue, PROJECT_ROOT . '/docs', $names);

    foreach ($problems as $problem) {
        fwrite(STDERR, "{$problem}\n");
    }

    if ($problems !== []) {
        return 1;
    }

    echo "docs/_extra/catalogue.json OK.\n";

    return 0;
}

// See generate-composer.php for the entry-point guard.
if (PHP_SAPI === 'cli' && current(get_included_files()) === __FILE__) {
    exit(docsCatalogueMain());
}
