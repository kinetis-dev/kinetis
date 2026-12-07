<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Id;

/** An ORM entity written in the same session as an aggregate's events. */
#[Entity(table: 'acme_shipments')]
final class Shipment
{
    #[Id]
    public string $orderId;

    public string $carrier;

    public static function of(string $orderId, string $carrier): self
    {
        $shipment = new self();
        $shipment->orderId = $orderId;
        $shipment->carrier = $carrier;

        return $shipment;
    }
}
