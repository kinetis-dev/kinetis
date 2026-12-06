<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Id;

/** An entity with an assigned identifier typed as a value object. */
#[Entity(table: 'purchases')]
final class Purchase
{
    #[Id, Column(converter: PurchaseIdConverter::class)]
    public PurchaseId $id;

    public string $item;

    public function __construct(PurchaseId $id, string $item)
    {
        $this->id = $id;
        $this->item = $item;
    }
}
