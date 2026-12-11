<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\ByteStream\ReadableStream;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Socket\InternetAddress;
use Kinetis\Http\Exception\UntrustedForwardedHeaderException;
use Kinetis\Http\TrustedProxies;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Converts between amphp's request and response and PSR-7, the way the
 * other adapters do for their transports: a raw request out, so
 * `RequestBodyMiddleware` parses the body under every runtime alike, and
 * the application's response back.
 *
 * @internal
 */
final class MessageMapper
{
    private function __construct() {}

    /**
     * The request as the client sent it, with the scheme and authority
     * settled the way `SuperglobalsBridge` settles them: the scheme this
     * listener serves (`http`), moved by `X-Forwarded-Proto` only from a
     * peer {@see TrustedProxies} trusts, and the authority taken from the
     * `Host` header the client sent rather than the listener's own port.
     * `REMOTE_ADDR` is the socket peer.
     *
     * @throws UntrustedForwardedHeaderException for a forwarded scheme a
     *     trusted edge sent but no reader can settle
     * @throws UnreadableHostException for a `Host` header no URI can hold
     * @throws \InvalidArgumentException for a header name PSR-7 refuses
     */
    public static function toServerRequest(
        Request $request,
        RequestBodyStream $body,
        TrustedProxies $trustedProxies,
    ): ServerRequestInterface {
        $remote = $request->getClient()->getRemoteAddress();
        $method = $request->getMethod();
        $ampUri = $request->getUri();
        $path = $ampUri->getPath();
        $query = $ampUri->getQuery();
        $target = $path . ($query !== '' ? '?' . $query : '');
        // amphp reads an asterisk-form target (`OPTIONS *`) and a CONNECT
        // authority into an empty path; the first is `*`, as a SAPI
        // reports it.
        $requestTarget = $path === '' && $method !== 'CONNECT' ? '*' : $target;
        $now = microtime(true);

        $scheme = $trustedProxies->forwardedScheme(
            $remote instanceof InternetAddress ? $remote->getAddress() : null,
            implode(', ', $request->getHeaderArray('x-forwarded-proto')),
        ) ?? 'http';
        $declaredHost = $request->getHeader('host');

        // amphp's HTTP/1.1 driver admits only a request with one Host
        // matching `reg-name or [IPv6] with an optional port`, and an
        // origin- or absolute-form path that starts with "/" (or is empty),
        // so parsing the composed URI reads back the same host, port, path
        // and query, through the same filters, the with*() calls would set,
        // in one pass instead of one clone each. A request built without a
        // Host (never one the driver hands over) has no authority to compose.
        // The driver's Host check admits a port past 65535, which no URI
        // can hold.
        try {
            $uri = $declaredHost !== null && $declaredHost !== ''
                ? new Uri($scheme . '://' . $declaredHost . $target)
                : (new Uri())->withScheme($scheme)->withPath($path)->withQuery($query);
        } catch (\InvalidArgumentException) {
            throw UnreadableHostException::create();
        }

        // amphp's header parser admits the field values Nyholm admits,
        // already trimmed, and also field names holding a NUL or a byte past
        // 0x7F, which Nyholm refuses. They are refused here, with Nyholm's
        // exception, before any header is read. amphp keys names lower-cased.
        if (preg_match("@[^!#$%&'*+.^_`|~0-9a-z-]@", implode('', array_keys($request->getHeaders()))) === 1) {
            throw new \InvalidArgumentException('Header name must be an RFC 7230 compatible string');
        }

        return new LazyServerRequest($request, $body, $method, $uri, $requestTarget, $query, $now);
    }

    /**
     * The application's response, buffered: status, reason phrase,
     * every header value (each `Set-Cookie` line kept as its own field)
     * and the body. amphp sets `Content-Length` from the body, which is
     * the length it then writes.
     *
     * For `$head`, the application's own `Content-Length` is kept: the
     * length the `GET` body would have, declared over a body a handler
     * may leave empty. amphp writes no body for `HEAD` and sends the
     * header as set.
     *
     * `$closeConnection` ends the connection after this response, for a
     * response sent before the request body was read: the unread bytes
     * would otherwise be parsed as the next request.
     *
     * `$body` replaces the response's own body with a stream amphp reads
     * as it sends, for a streamed response. amphp sends it with no
     * `Content-Length`: chunked on an HTTP/1.1 connection it keeps open,
     * and ended by closing the connection otherwise.
     */
    public static function toAmphpResponse(
        ResponseInterface $response,
        bool $head = false,
        bool $closeConnection = false,
        ?ReadableStream $body = null,
    ): Response {
        $amphp = new Response($response->getStatusCode(), [], $body ?? (string) $response->getBody());
        $reason = $response->getReasonPhrase();

        if ($reason !== '' && $reason !== $amphp->getReason()) {
            $amphp->setStatus($response->getStatusCode(), $reason);
        }

        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;

            if (strcasecmp($name, 'Content-Length') === 0 || $name === '') {
                continue;
            }

            // amphp stores a string value as it is, and runs an array
            // through a per-value cast; PSR-7 values are already strings.
            $amphp->setHeader($name, \count($values) === 1 ? $values[array_key_first($values)] : $values);
        }

        if ($head && $response->hasHeader('Content-Length')) {
            $amphp->setHeader('content-length', $response->getHeaderLine('Content-Length'));
        }

        if ($closeConnection) {
            $amphp->setHeader('connection', 'close');
        }

        return $amphp;
    }
}
