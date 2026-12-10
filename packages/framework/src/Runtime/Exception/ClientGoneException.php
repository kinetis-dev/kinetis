<?php

declare(strict_types=1);

namespace Kinetis\Runtime\Exception;

use RuntimeException;
use Throwable;

/**
 * Thrown by {@see \Kinetis\Runtime\ResponseWriter::write()} when the
 * client of the streamed response has left. The bytes were not
 * delivered, and nothing written afterwards will be.
 *
 * The client's departure, not a server failure: an emitter lets it
 * propagate, and the runtime adapter that invoked the emitter records
 * it below error level.
 */
final class ClientGoneException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The client of this streamed response has gone.', previous: $previous);
    }
}
