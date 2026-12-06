<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

use Kinetis\Orm\Attributes\Entity;

/**
 * Hydration writes $number; the constructor writes $issuer for a new
 * entity, and the ORM writes it for a loaded one.
 */
#[Entity(table: 'receipts')]
final class ReadonlyEntity
{
    public int $id;

    public readonly string $number;

    public readonly string $issuer;

    public function __construct(int $id, string $issuer)
    {
        $this->id = $id;
        $this->issuer = $issuer;
    }
}
