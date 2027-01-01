<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures\Replicas;

use Kinetis\Orm\Attributes\Entity;

/** A replica_writes row, which only the server it was written on holds. */
#[Entity(table: 'replica_writes')]
final class ReplicaWrite
{
    public int $id;

    public string $note;
}
