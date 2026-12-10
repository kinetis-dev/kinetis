<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Kinetis\Http\StringStream;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

final class PlainTextResponse
{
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

        $headers['Content-Type'] = 'text/plain; charset=utf-8';

        return new Response(
            status: $status,
            headers: $headers,
            body: new StringStream($text),
        );
    }
}
