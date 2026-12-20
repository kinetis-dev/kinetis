<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

final class HtmlResponse
{
    /**
     * @param array<string, string> $headers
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

        $headers['Content-Type'] = 'text/html; charset=utf-8';

        return new BufferedResponse($status, $headers, $html);
    }
}
