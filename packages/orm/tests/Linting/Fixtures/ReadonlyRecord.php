<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

use Kinetis\Orm\Attributes\Entity;

/** A readonly entity class whose properties hydration alone writes. */
#[Entity(table: 'audit_records')]
final readonly class ReadonlyRecord
{
    public string $id;

    public string $action;
}
