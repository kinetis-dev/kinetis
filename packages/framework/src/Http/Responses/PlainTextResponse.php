<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

final class PlainTextResponse
{
    /**
     * The fixed Content-Type as BufferedResponse stores it, for
     * {@see BufferedResponse::withPreparedHeader()}.
     */
    private const array CONTENT_TYPE = ['Content-Type', 'content-type', ['text/plain; charset=utf-8'], "Content-Type: text/plain; charset=utf-8\r\n"];

    /**
     * @param array<string, string> $headers
     */
    public static function create(string $text, int $status = 200, array $headers = []): ResponseInterface
    {
        foreach ($headers as $name => $_) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                unset($headers[$name]);
            }
        }

        return BufferedResponse::withPreparedHeader($status, $headers, $text, self::CONTENT_TYPE);
    }
}
