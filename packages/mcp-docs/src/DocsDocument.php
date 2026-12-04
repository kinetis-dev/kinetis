<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

/**
 * One fetched file: its text, the Git ref it was actually served from —
 * a release tag, or `main` — and a warning for every way that differs
 * from the release installed in this project, or for a cached copy
 * served because the origin refused.
 */
final readonly class DocsDocument
{
    /**
     * @param list<string> $warnings
     */
    public function __construct(
        public string $text,
        public string $ref,
        public array $warnings,
    ) {}
}
