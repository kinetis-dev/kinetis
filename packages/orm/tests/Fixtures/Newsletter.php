<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;

/** A converted property whose converter returns the wrong class. */
#[Entity(table: 'newsletters')]
final class Newsletter
{
    public int $id;

    #[Column(converter: WrongClassConverter::class)]
    public Email $sender;
}
