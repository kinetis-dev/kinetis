<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Exception;

use RuntimeException;

/**
 * Thrown into a tool by {@see \Kinetis\McpProtocol\ProgressEmitter::report()}
 * once the transport has observed that the client cancelled the call, so
 * a tool that reports progress stops at its next report. Nothing the call
 * produces afterwards reaches the client.
 */
final class RequestCancelledException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The client cancelled this request.');
    }
}
