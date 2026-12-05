<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use InvalidArgumentException;

/** A value object whose constructor is its only way in, so every Email is valid. */
final readonly class Email
{
    public function __construct(public string $value)
    {
        if (!str_contains($value, '@')) {
            throw new InvalidArgumentException("\"{$value}\" is not an email address.");
        }
    }
}
