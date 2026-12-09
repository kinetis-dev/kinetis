<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Kinetis\Http\StringStream;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

final class JsonResponse
{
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

        $headers['Content-Type'] = 'application/json';

        return new Response(
            status: $status,
            headers: $headers,
            body: new StringStream(json_encode($data, JSON_THROW_ON_ERROR)),
        );
    }
}
