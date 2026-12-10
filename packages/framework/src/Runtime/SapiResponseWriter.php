<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

use Kinetis\Runtime\Exception\ClientGoneException;

/**
 * The writer FPM and FrankenPHP pass a streamed response's emitter: each
 * write is echoed, pushed through an open output buffer, and flushed to
 * the SAPI, which sends it to the client at once.
 *
 * The SAPI marks the connection aborted only when a flush finds the
 * client gone, so the check follows the flush, and a write that reached
 * a closed connection is the one that throws.
 *
 * Stateless and request-neutral, like {@see SapiClientConnection}.
 *
 * @internal
 */
final class SapiResponseWriter implements ResponseWriter
{
    #[\Override]
    public function write(string $bytes): void
    {
        /**
         * The application's own streamed body, which this boundary
         * emits verbatim.
         *
         * @psalm-suppress TaintedInput
         */
        echo $bytes;

        if (\ob_get_level() > 0) {
            \ob_flush();
        }

        \flush();

        if (\connection_aborted() === 1) {
            throw new ClientGoneException();
        }
    }
}
