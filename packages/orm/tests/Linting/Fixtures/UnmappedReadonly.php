<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Linting\Fixtures;

/** The shape of ReadonlyEntity without #[Entity]: nothing writes $number. */
final class UnmappedReadonly
{
    public int $id;

    public readonly string $number;

    public function __construct(int $id)
    {
        $this->id = $id;
    }
}
