<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App\Http;

use Attribute;
use Kinetis\Http\Attributes\RouteAttribute;

/**
 * A `HEAD` route. Kinetis routes `HEAD` only to a route that declares
 * it, under every runtime.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Head implements RouteAttribute
{
    public function __construct(
        private string $path,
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
        return 200;
    }

    #[\Override]
    public function where(): array
    {
        return [];
    }
}
