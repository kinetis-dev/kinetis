<?php

declare(strict_types=1);

namespace Kinetis\McpDocs;

/**
 * One repository whose `docs/` directory this server reads: the URI
 * prefix its pages are served under, the GitHub repository, and the
 * package whose installed release pins the source's own catalogue,
 * `docs/_extra/catalogue.json`.
 */
final readonly class DocsSource
{
    private function __construct(
        public string $uriPrefix,
        public string $repository,
        public string $ownerPackage,
    ) {}

    public static function kinetis(): self
    {
        return new self('kinetis://docs/', 'kinetis-dev/kinetis', 'kinetis/framework');
    }

    public static function vector(): self
    {
        return new self('kinetis://vector/', 'kinetis-dev/vector-dev', 'kinetis/vector');
    }

    /** @return list<self> */
    public static function all(): array
    {
        return [self::kinetis(), self::vector()];
    }
}
