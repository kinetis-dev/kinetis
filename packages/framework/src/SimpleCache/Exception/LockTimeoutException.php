<?php

declare(strict_types=1);

namespace Kinetis\SimpleCache\Exception;

use RuntimeException;

final class LockTimeoutException extends RuntimeException
{
    public static function forLock(string $name, float $waitSeconds): self
    {
        return new self("Lock \"{$name}\" is held by another caller and was not released within {$waitSeconds} s.");
    }
}
