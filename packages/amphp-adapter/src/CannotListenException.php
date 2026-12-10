<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use RuntimeException;

/**
 * The supervisor could not bind the listening socket, so no server
 * process starts: the address is taken, not held by this host, or not
 * permitted.
 *
 * @internal
 */
final class CannotListenException extends RuntimeException
{
    public static function create(string $address, string $reason, int $errno): self
    {
        return new self("Could not listen on {$address}: {$reason} ({$errno})");
    }
}
