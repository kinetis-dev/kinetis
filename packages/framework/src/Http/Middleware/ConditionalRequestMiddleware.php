<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware;

use DateTimeImmutable;
use DateTimeZone;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\StringStream;
use Kinetis\Runtime\StreamableResponseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Answers a conditional GET, HEAD or QUERY request with `304 Not
 * Modified` when the client's copy is current (RFC 9110 §13.2.2).
 *
 * Only a buffered `200` takes part. One whose handler set neither
 * `ETag` nor `Last-Modified` gets a weak `ETag` hashed from its body;
 * a validator the handler set is kept as it is. `If-None-Match`, when
 * sent, decides alone: `*`, or any entity tag in its list equal to the
 * `ETag` by weak comparison. Otherwise `If-Modified-Since` decides,
 * when the response has a `Last-Modified`: the response is not modified
 * when that date is at or before the requested one. A date that is not
 * an IMF-fixdate is ignored.
 *
 * The `304` is the `200` without its body, `Content-Type` and
 * `Content-Length`; every other header stays. The handler runs either
 * way, so the saving is the bytes sent, not the work done. The instance
 * holds nothing, so it is request-neutral as global or route middleware.
 */
final readonly class ConditionalRequestMiddleware implements MiddlewareInterface
{
    private const string DATE = 'D, d M Y H:i:s \G\M\T';

    /** An entity tag, weak or strong, as RFC 9110 §8.8.3 writes it. */
    private const string ENTITY_TAG = '~(?:W/)?"[\x21\x23-\x7E\x80-\xFF]*"~';

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $method = $request->getMethod();

        if (
            ($method !== 'GET' && $method !== 'HEAD' && $method !== 'QUERY')
            || $response->getStatusCode() !== 200
            || $response instanceof StreamableResponseInterface
        ) {
            return $response;
        }

        if (!$response->hasHeader('ETag') && !$response->hasHeader('Last-Modified')) {
            $body = $response instanceof BufferedResponse ? $response->contents() : (string) $response->getBody();
            $response = $response->withHeader('ETag', 'W/"' . hash('xxh128', $body) . '"');
        }

        if (!self::notModified($request, $response)) {
            return $response;
        }

        return $response
            ->withStatus(304)
            ->withoutHeader('Content-Type')
            ->withoutHeader('Content-Length')
            ->withBody(new StringStream(''));
    }

    private static function notModified(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if ($request->hasHeader('If-None-Match')) {
            $condition = trim($request->getHeaderLine('If-None-Match'));

            if ($condition === '*') {
                return true;
            }

            $current = self::opaque(trim($response->getHeaderLine('ETag')));
            preg_match_all(self::ENTITY_TAG, $condition, $tags);

            foreach ($tags[0] as $tag) {
                if (self::opaque($tag) === $current) {
                    return true;
                }
            }

            return false;
        }

        $since = self::date($request->getHeaderLine('If-Modified-Since'));
        $modified = self::date($response->getHeaderLine('Last-Modified'));

        return $since !== null && $modified !== null && $modified <= $since;
    }

    /** The entity tag without its weakness indicator: weak comparison. */
    private static function opaque(string $tag): string
    {
        return str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag;
    }

    /** The time an IMF-fixdate names, or null for anything else. */
    private static function date(string $value): ?int
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE, $value, new DateTimeZone('UTC'));

        if ($date === false || gmdate(self::DATE, $date->getTimestamp()) !== $value) {
            return null;
        }

        return $date->getTimestamp();
    }
}
