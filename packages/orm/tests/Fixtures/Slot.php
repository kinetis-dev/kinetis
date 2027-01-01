<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\BelongsTo;
use Kinetis\Orm\Attributes\Entity;

/** An owned child whose class is not final, so a collection can hold an unmapped subclass of it. */
#[Entity(table: 'slots')]
class Slot
{
    public int $id;

    #[BelongsTo]
    public Tray $tray;
}
