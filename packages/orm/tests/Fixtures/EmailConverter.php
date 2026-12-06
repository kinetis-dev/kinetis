<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Converter;
use Override;

/** @implements Converter<Email> */
final class EmailConverter implements Converter
{
    #[Override]
    public function toDatabase(object $value): string
    {
        /** @var Email $value */
        return $value->value;
    }

    #[Override]
    public function fromDatabase(int|float|string|bool $value): Email
    {
        return new Email((string) $value);
    }
}
