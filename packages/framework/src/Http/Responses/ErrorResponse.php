<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use Psr\Http\Message\ResponseInterface;

/**
 * The framework's own error-body shape (`{"error": "..."}`), used for
 * every error response it produces itself (an unmatched route, a
 * validation failure, a caught `HttpStatusExceptionInterface`, an
 * unhandled exception's production body), so `$message` is not
 * necessarily framework-controlled text: it can be a satellite package's
 * own exception message, or (via `HttpStatusExceptionInterface`)
 * something an application constructed itself. It must never be the
 * reason this call fails.
 */
final class ErrorResponse
{
    /**
     * The fixed Content-Type as BufferedResponse stores it, for
     * {@see BufferedResponse::withPreparedHeader()}.
     */
    private const array CONTENT_TYPE = ['Content-Type', 'content-type', ['application/json'], "Content-Type: application/json\r\n"];

    /**
     * @param array<string, string> $headers merged with the fixed
     *   Content-Type, appended last so no existing positional call
     *   shifts which argument lands where. Used by Kernel to attach the
     *   RFC 9110-required `Allow` header on a 405 response, alongside the
     *   existing JSON body.
     */
    public static function create(int $status, string $message, array $headers = []): ResponseInterface
    {
        // JSON_INVALID_UTF8_SUBSTITUTE: $message can be arbitrary text
        // handed in from outside this class (an exception's own message is
        // never validated as UTF-8 anywhere upstream), so malformed bytes
        // there must degrade to a substitute character, not an uncaught
        // JsonException that would replace this response's own declared
        // $status with a 500 several layers away from wherever the
        // exception actually came from.
        $body = json_encode(['error' => $message], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        // A caller's own Content-Type, in any case, merges with or gives
        // way to the fixed one as the spread decides, so the prepared
        // header is added only when there is no caller header at all.
        if ($headers === []) {
            return BufferedResponse::withPreparedHeader($status, [], $body, self::CONTENT_TYPE);
        }

        return new BufferedResponse($status, [...$headers, 'Content-Type' => 'application/json'], $body);
    }
}
