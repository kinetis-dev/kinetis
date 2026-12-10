<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use RuntimeException;

/**
 * A `Host` header amphp admitted that no URI can hold: a port past 65535
 * passes amphp's Host check. Answered with the fixed `400` an unreadable
 * forwarded scheme gets, before the handler runs.
 *
 * @internal
 */
final class UnreadableHostException extends RuntimeException
{
    public static function create(): self
    {
        return new self('The Host header names an authority no URI can hold.');
    }
}
