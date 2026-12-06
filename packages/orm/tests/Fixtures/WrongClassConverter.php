<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Converter;
use stdClass;

/** Reads every column value as a stdClass, never the Email its property declares. */
final class WrongClassConverter implements Converter
{
    public function toDatabase(object $value): string
    {
        return '';
    }

    public function fromDatabase(int|float|string|bool $value): object
    {
        return new stdClass();
    }
}
