<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

use Kinetis\Runtime\Exception\ClientGoneException;

/**
 * Where a streamed response's emitter writes its body: the runtime that
 * serves the request passes one to the emitter of a
 * {@see StreamableResponseInterface}, and the emitter writes its body
 * through nothing else: under a CLI server, `echo` reaches the process's
 * standard output, not the client.
 *
 * Each call is delivered whole and in call order, also when several
 * Fibers write through one writer, so a frame written in one call is
 * never split by another.
 */
interface ResponseWriter
{
    /**
     * Sends $bytes towards the client. May suspend the calling Fiber
     * until the client has taken enough of what was written before.
     *
     * @throws ClientGoneException once the runtime knows the client left;
     *     every later write throws it too
     */
    public function write(string $bytes): void;
}
