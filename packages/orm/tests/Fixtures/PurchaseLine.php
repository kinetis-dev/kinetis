<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\BelongsTo;
use Kinetis\Orm\Attributes\Entity;

/** References a Purchase, whose typed identifier its foreign key stores as an int. */
#[Entity(table: 'purchase_lines')]
final class PurchaseLine
{
    public int $id;

    #[BelongsTo]
    public Purchase $purchase;

    public int $quantity;

    public function __construct(int $id, Purchase $purchase, int $quantity)
    {
        $this->id = $id;
        $this->purchase = $purchase;
        $this->quantity = $quantity;
    }
}
