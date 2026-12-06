<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures;

final readonly class ParcelShipped
{
    public function __construct(public int $parcelId) {}
}
