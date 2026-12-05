<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

use Kinetis\Orm\Attributes\Entity;
use Kinetis\Orm\Attributes\Transient;

/**
 * `MetadataRegistry::entity()` skips a `#[Transient]` property, so the
 * extension must leave both standing for both rules while it still
 * covers the mapped identifier.
 */
#[Entity(table: 'baskets')]
final class TransientEntity
{
    private int $id = 0;

    /** @var list<object> */
    #[Transient]
    private array $pendingEvents = [];

    #[Transient]
    private ?int $cursor = null;

    public function record(object $event): void
    {
        $this->pendingEvents[] = $event;
    }

    public function rewind(): void
    {
        $this->cursor = null;
    }
}
