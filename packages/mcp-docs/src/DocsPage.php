<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

/**
 * One entry of a source's catalogue: the page's path under that
 * repository's `docs/`, the name and description a client sees in
 * `resources/list`, and the package whose installed release pins the
 * page.
 */
final readonly class DocsPage
{
    public function __construct(
        public DocsSource $source,
        public string $path,
        public string $name,
        public string $description,
        public string $package,
    ) {}

    /** The source's URI prefix and the path without its `.md` suffix. */
    public function uri(): string
    {
        return $this->source->uriPrefix . substr($this->path, 0, -\strlen('.md'));
    }
}
