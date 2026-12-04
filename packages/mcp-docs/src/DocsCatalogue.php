<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

use JsonException;
use Kinetis\McpDocs\Exception\DocsFetchException;

/**
 * The pages this server exposes, read from each source's own published
 * catalogue, `docs/_extra/catalogue.json`, at the installed release of
 * the source's owner package — falling back to `main` exactly as a page
 * does. The monorepo validates its catalogue against `docs/` on every
 * change, so the list matches the pages of the release it is read at.
 *
 * A source whose catalogue cannot be read contributes no pages, and the
 * reason is returned as a warning; an entry that does not carry the
 * published shape is skipped the same way, so a malformed line can
 * neither break the listing nor put an unsafe path into a URL.
 */
final readonly class DocsCatalogue
{
    public const string MIME_TYPE = 'text/markdown';

    private const string CATALOGUE_PATH = '_extra/catalogue.json';

    /**
     * @param list<DocsSource>|null $sources null is {@see DocsSource::all()}
     */
    public function __construct(private DocsFetcher $fetcher, private ?array $sources = null) {}

    /**
     * Every page of every readable source, and a warning for each
     * source that contributes nothing and each skipped entry. Serving a
     * catalogue from main is the normal state of an unreleased or absent
     * owner package, not a warning.
     *
     * @return array{pages: list<DocsPage>, warnings: list<string>}
     */
    public function load(): array
    {
        $pages = [];
        $warnings = [];

        foreach ($this->sources ?? DocsSource::all() as $source) {
            try {
                $document = $this->fetcher->fetch($source, self::CATALOGUE_PATH, $source->ownerPackage);
                $catalogue = json_decode($document->text, true, flags: JSON_THROW_ON_ERROR);
            } catch (DocsFetchException | JsonException $e) {
                $warnings[] = "{$source->repository} contributes no pages: {$e->getMessage()}";

                continue;
            }

            $entries = \is_array($catalogue) && ($catalogue['version'] ?? null) === 1 ? $catalogue['pages'] ?? null : null;

            if (!\is_array($entries)) {
                $warnings[] = "{$source->repository} contributes no pages: its catalogue is not version 1.";

                continue;
            }

            foreach ($entries as $entry) {
                $page = self::page($source, $entry);

                if ($page === null) {
                    $warnings[] = "{$source->repository} catalogue: skipped an entry without the published shape.";

                    continue;
                }

                $pages[] = $page;
            }
        }

        return ['pages' => $pages, 'warnings' => $warnings];
    }

    private static function page(DocsSource $source, mixed $entry): ?DocsPage
    {
        if (!\is_array($entry)) {
            return null;
        }

        $path = $entry['path'] ?? null;
        $title = $entry['title'] ?? null;
        $description = $entry['description'] ?? null;
        $package = $entry['package'] ?? null;

        if (!\is_string($path) || !\is_string($title) || !\is_string($description) || !\is_string($package)
            || $title === '' || $description === ''
            || preg_match('#^[a-z0-9][a-z0-9-]*(?:/[a-z0-9][a-z0-9-]*)*\.md$#', $path) !== 1
            || preg_match('#^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$#', $package) !== 1) {
            return null;
        }

        return new DocsPage($source, $path, $title, $description, $package);
    }
}
