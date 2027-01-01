<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Attribute;
use Kinetis\Http\Attributes\RouteAttribute;

/**
 * A route for any HTTP method, OPTIONS included, which has no attribute
 * of its own.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class MethodRoute implements RouteAttribute
{
    public function __construct(
        private string $method,
        private string $path,
    ) {}

    #[\Override]
    public function httpMethod(): string
    {
        return $this->method;
    }

    #[\Override]
    public function path(): string
    {
        return $this->path;
    }

    #[\Override]
    public function status(): int
    {
        return 200;
    }

    #[\Override]
    public function where(): array
    {
        return [];
    }
}
