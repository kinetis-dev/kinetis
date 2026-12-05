<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Entity;

/**
 * Asymmetric visibility: outside code reads every property and writes
 * none, and only the entity's own methods change them.
 */
#[Entity(table: 'wallets')]
final class Wallet
{
    public private(set) int $id;

    public private(set) int $balance = 0;

    public protected(set) string $owner;

    public function __construct(int $id, string $owner)
    {
        $this->id = $id;
        $this->owner = $owner;
    }

    public function deposit(int $amount): void
    {
        $this->balance += $amount;
    }

    public function transferTo(string $owner): void
    {
        $this->owner = $owner;
    }
}
