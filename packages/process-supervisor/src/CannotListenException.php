<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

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
    /**
     * stream_socket_server() leaves both out-parameters null when it
     * fails before the OS is asked.
     */
    public static function create(string $address, ?string $reason, ?int $errno): self
    {
        return new self(sprintf('Could not listen on %s: %s (%s)', $address, $reason ?? 'unknown error', $errno ?? '?'));
    }
}
