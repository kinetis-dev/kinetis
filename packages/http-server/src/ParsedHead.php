<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

/**
 * One request's line and header section as {@see RequestParser::head()}
 * read them, with its framing settled.
 *
 * @internal
 */
final readonly class ParsedHead
{
    /**
     * @param string $requestTarget the target as a SAPI reports it: `*`,
     *     the path and query, or a `CONNECT` authority
     * @param ?string $authority the absolute-form target's authority, or
     *     else the `Host` header; null when neither names one
     * @param '1.0'|'1.1' $protocolVersion
     * @param array<string, list<string>> $headers one value per field
     *     name, under the case the client sent first, repeated fields
     *     folded: `, ` between values, `; ` for `Cookie`
     * @param array<string, string> $headerNames each lower-case name =>
     *     the name its value is stored under
     * @param int $length the bytes the line and header section take,
     *     the terminating empty line included
     * @param ?int $contentLength the declared length, when the request
     *     declares one and is not chunked
     * @param bool $keepAlive whether the connection may carry another
     *     request after this one
     */
    public function __construct(
        public string $method,
        public string $requestTarget,
        public string $path,
        public string $query,
        public ?string $authority,
        public string $protocolVersion,
        public array $headers,
        public array $headerNames,
        public int $length,
        public ?int $contentLength,
        public bool $chunked,
        public bool $keepAlive,
        public bool $expectsContinue,
    ) {}

    /** Whether a body follows the header section. */
    public function declaresBody(): bool
    {
        return $this->chunked || ($this->contentLength ?? 0) > 0;
    }
}
