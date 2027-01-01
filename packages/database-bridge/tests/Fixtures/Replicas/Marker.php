<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests\Fixtures\Replicas;

use Kinetis\Orm\Attributes\Entity;

/** The one row of replica_markers, naming the server that holds it. */
#[Entity(table: 'replica_markers')]
final class Marker
{
    public int $id;

    public string $server;
}
