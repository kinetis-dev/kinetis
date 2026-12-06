<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use InvalidArgumentException;
use Kinetis\Orm\Converter;

/** @implements Converter<PurchaseId> */
final class PurchaseIdConverter implements Converter
{
    public function toDatabase(object $value): int
    {
        /** @var PurchaseId $value */
        return $value->value;
    }

    /** An integer column may arrive as its decimal string. */
    public function fromDatabase(int|float|string|bool $value): PurchaseId
    {
        if (is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        }

        return is_int($value) ? new PurchaseId($value) : throw new InvalidArgumentException('A purchase id is an integer.');
    }
}
