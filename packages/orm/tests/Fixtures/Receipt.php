<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Id;

/** An entity with a generated identifier, readonly columns and one mutable column. */
#[Entity(table: 'receipts')]
final class Receipt
{
    #[Id(generated: true)]
    public ?int $id = null;

    public readonly string $number;

    #[Column(converter: EmailConverter::class)]
    public readonly Email $payer;

    public string $note;

    public function __construct(string $number, Email $payer, string $note)
    {
        $this->number = $number;
        $this->payer = $payer;
        $this->note = $note;
    }
}
