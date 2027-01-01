<?php

declare(strict_types=1);

namespace Kinetis\Http\Attributes;

use Attribute;

/**
 * Routes HTTP QUERY requests (RFC 10008): a safe, idempotent request that
 * carries its query in the body. Bind that body with `#[Body]`;
 * `#[Query]` binds query-string values instead.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class QueryMethod implements RouteAttribute
{
    /**
     * @param array<string,string> $where see RouteAttribute::where()
     */
    public function __construct(
        private string $path,
        private int $status = 200,
        private array $where = [],
    ) {}

    #[\Override]
    public function httpMethod(): string
    {
        return 'QUERY';
    }

    #[\Override]
    public function path(): string
    {
        return $this->path;
    }

    #[\Override]
    public function status(): int
    {
        return $this->status;
    }

    #[\Override]
    public function where(): array
    {
        return $this->where;
    }
}
