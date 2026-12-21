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
     * The response every call with the default status and no caller
     * header starts from: 200, its reason phrase and the Content-Type,
     * with an empty body. Built on the first such call and kept for the
     * worker's lifetime; only ever cloned, never returned or edited, so
     * it holds nothing a request wrote.
     */
    // @phpstan-ignore kinetis.noStaticProperties (derived from a class constant alone; no request reaches it)
    private static ?BufferedResponse $template = null;

    /**
     * @param array<string, string> $headers
     */
    public static function create(mixed $data, int $status = 200, array $headers = []): ResponseInterface
    {
        if ($status === 200 && $headers === []) {
            return (self::$template ??= BufferedResponse::withPreparedHeader(200, [], '', self::CONTENT_TYPE))
                ->withContents(json_encode($data, JSON_THROW_ON_ERROR));
        }

        foreach ($headers as $name => $_) {
            if (strcasecmp((string) $name, 'Content-Type') === 0) {
                unset($headers[$name]);
            }
        }

        return BufferedResponse::withPreparedHeader($status, $headers, json_encode($data, JSON_THROW_ON_ERROR), self::CONTENT_TYPE);
    }
}
