<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

final class HtmlResponse
{
    /**
     * The fixed Content-Type as BufferedResponse stores it, for
     * {@see BufferedResponse::withPreparedHeader()}.
     */
    private const array CONTENT_TYPE = ['Content-Type', 'content-type', ['text/html; charset=utf-8'], "Content-Type: text/html; charset=utf-8\r\n"];

    /**
     * @param array<string, string> $headers
     * @psalm-taint-sink html $html
     */
    public static function create(string $html, int $status = 200, array $headers = []): ResponseInterface
    {
        foreach ($headers as $name => $_) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                // The caller's own Content-Type is validated and then
                // replaced, as on a Nyholm response built with it.
                return (new BufferedResponse($status, $headers, $html))->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        }

        return BufferedResponse::withPreparedHeader($status, $headers, $html, self::CONTENT_TYPE);
    }
}
