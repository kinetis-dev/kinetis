<?php

declare(strict_types=1);

namespace Kinetis\Http\Attributes;

use Attribute;

/**
 * Routes HEAD requests to a dedicated action. Without one, a HEAD request
 * runs the GET route for the same path and the Kernel drops the body.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Head implements RouteAttribute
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
        return 'HEAD';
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
