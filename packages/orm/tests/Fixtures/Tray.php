<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\HasMany;

/** An aggregate root whose owned collection targets an entity class that is not final. */
#[Entity(table: 'trays')]
final class Tray
{
    public int $id;

    /** @var list<Slot> */
    #[HasMany(target: Slot::class, mappedBy: 'tray', owned: true)]
    public array $slots;
}
