<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\ManyToMany;

/** Owns a join collection of Purchases, whose join column stores their typed identifier's int. */
#[Entity(table: 'coupons')]
final class Coupon
{
    public int $id;

    /** @var list<Purchase> */
    #[ManyToMany(target: Purchase::class, table: 'coupon_purchases', joinColumn: 'coupon_id', inverseJoinColumn: 'purchase_id')]
    public array $purchases;

    /** @param list<Purchase> $purchases */
    public function __construct(int $id, array $purchases)
    {
        $this->id = $id;
        $this->purchases = $purchases;
    }
}
