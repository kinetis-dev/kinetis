<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Cache\CacheableDiscoveryInterface;
use Kinetis\Cache\DiscoveryContext;

final class InspectSection implements CacheableDiscoveryInterface
{
    #[\Override]
    public static function compile(DiscoveryContext $context): array
    {
        return ['entries' => ['nightly-report']];
    }

    #[\Override]
    public static function fromArray(array $data): static
    {
        return new self();
    }
}
