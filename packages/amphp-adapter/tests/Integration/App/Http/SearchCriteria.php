<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App\Http;

/** The body a QUERY request to `/search` carries. */
final readonly class SearchCriteria
{
    public function __construct(
        public string $term,
        public int $limit,
    ) {}
}
