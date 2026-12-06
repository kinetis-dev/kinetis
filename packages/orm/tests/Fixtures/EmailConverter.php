<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Converter;

/** @implements Converter<Email> */
final class EmailConverter implements Converter
{
    public function toDatabase(object $value): string
    {
        /** @var Email $value */
        return $value->value;
    }

    public function fromDatabase(int|float|string|bool $value): Email
    {
        return new Email((string) $value);
    }
}
