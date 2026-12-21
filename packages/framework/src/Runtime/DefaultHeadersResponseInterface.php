<?php

declare(strict_types=1);

namespace Kinetis\Runtime;

/**
 * Opted into by a ResponseInterface that can add several headers in one
 * clone. {@see \Kinetis\Http\Middleware\SecurityHeadersMiddleware} hands
 * it the headers every response carries unless it already sets its own,
 * instead of one `withHeader()` clone per missing header.
 */
interface DefaultHeadersResponseInterface
{
    /**
     * An instance carrying every header in $headers that this response
     * does not already carry, compared case-insensitively, each under the
     * name and with the single value given. A header this response already
     * carries keeps its own name and values, and every other part of the
     * response is unchanged. Returns this instance when it carries them
     * all.
     *
     * The caller validated every name as an RFC 9110 field name and every
     * value as a field value, so the implementation need not validate
     * them again. Each header also comes with its line as it goes on the
     * wire, `Name: value` and CRLF, and $lines is every header's line in
     * $headers' order, for an implementation that keeps them.
     *
     * @param array<string, array{string, string, string}> $headers keyed by lowercase name, each a [name, value, line] triple
     * @param string $lines the lines of $headers, concatenated in its order
     */
    public function withDefaultHeaders(array $headers, string $lines): static;
}
