<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

final class RedirectResponse
{
    /**
     * @param array<string, string> $headers
     */
    public static function to(string $url, int $status = 302, array $headers = []): ResponseInterface
    {
        foreach ($headers as $name => $_) {
            if (strcasecmp((string) $name, 'Location') === 0) {
                // The caller's own Location is validated and then
                // replaced, as on a Nyholm response built with it.
                return (new BufferedResponse($status, $headers))->withHeader('Location', $url);
            }
        }

        $headers['Location'] = $url;

        return new BufferedResponse($status, $headers);
    }
}
