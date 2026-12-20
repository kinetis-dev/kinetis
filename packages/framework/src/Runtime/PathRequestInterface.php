<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

/**
 * Opted into by a ServerRequestInterface whose runtime already holds the
 * path it parsed from the request target. {@see \Kinetis\Http\Kernel}
 * then routes on it without building the request's URI.
 *
 * `uriPath()` returns exactly what `getUri()->getPath()` returns on the
 * same instance, encoding and normalisation included; an implementation
 * that cannot answer that from what it holds builds the URI and asks it.
 */
interface PathRequestInterface
{
    public function uriPath(): string;
}
