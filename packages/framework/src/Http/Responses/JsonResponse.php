<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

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

        return new BufferedResponse($status, $headers, json_encode($data, JSON_THROW_ON_ERROR));
    }
}
