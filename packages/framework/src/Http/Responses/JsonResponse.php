<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

final class JsonResponse
{
    /**
     * The fixed Content-Type as BufferedResponse stores it, for
     * {@see BufferedResponse::withPreparedHeader()}.
     */
    private const array CONTENT_TYPE = ['Content-Type', 'content-type', ['application/json'], "Content-Type: application/json\r\n"];

    /**
     * @param array<string, string> $headers
     */
    public static function create(mixed $data, int $status = 200, array $headers = []): ResponseInterface
    {
        foreach ($headers as $name => $_) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                unset($headers[$name]);
            }
        }

        return BufferedResponse::withPreparedHeader($status, $headers, json_encode($data, JSON_THROW_ON_ERROR), self::CONTENT_TYPE);
    }
}
