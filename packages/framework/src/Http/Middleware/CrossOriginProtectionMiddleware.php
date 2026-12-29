<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware;

use InvalidArgumentException;
use Kinetis\Http\Responses\ErrorResponse;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Refuses a cross-origin state-changing browser request from its
 * `Sec-Fetch-Site` and `Origin` headers, without a token: the check
 * Go's `net/http.CrossOriginProtection` performs.
 *
 * `GET`, `HEAD` and `OPTIONS` pass. A request carrying `Sec-Fetch-Site`
 * passes when it is `same-origin` or `none`; any other value passes
 * only from a trusted origin. Without `Sec-Fetch-Site`, a request with
 * no `Origin` passes, and one with an `Origin` passes when that
 * origin's authority equals the request URI's, or when the origin is
 * trusted. An empty authority on either side, `Origin: null` included,
 * is never equal. Everything else answers `403`.
 *
 * Each trusted origin is `scheme://host[:port]` and is stored in the
 * form Nyholm's `Uri` renders it, lowercase with a default port
 * dropped; a request's `Origin` is compared in the same form. The
 * instance holds only that set, so it is request-neutral as global or
 * route middleware. Request input never throws: an `Origin` that does
 * not parse is simply not trusted.
 */
final readonly class CrossOriginProtectionMiddleware implements MiddlewareInterface
{
    private const string REJECTED_MESSAGE = 'Cross-origin request rejected.';

    /** @var array<string, true> */
    private array $trustedOrigins;

    /**
     * @param list<string> $trustedOrigins origins allowed to make a
     *        cross-origin request, each `scheme://host[:port]`
     *
     * @throws InvalidArgumentException when an entry is not an origin
     */
    public function __construct(array $trustedOrigins = [])
    {
        $trusted = [];

        foreach ($trustedOrigins as $origin) {
            $normalised = self::normalise($origin);

            if ($normalised === null) {
                throw new InvalidArgumentException("The trusted origin \"{$origin}\" is not a scheme://host[:port] origin.");
            }

            $trusted[$normalised] = true;
        }

        $this->trustedOrigins = $trusted;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = $request->getMethod();

        if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') {
            return $handler->handle($request);
        }

        $origin = $request->getHeaderLine('Origin');

        if ($request->hasHeader('Sec-Fetch-Site')) {
            $site = $request->getHeaderLine('Sec-Fetch-Site');

            if ($site === 'same-origin' || $site === 'none' || $this->trusts($origin)) {
                return $handler->handle($request);
            }

            return ErrorResponse::create(403, self::REJECTED_MESSAGE);
        }

        if (!$request->hasHeader('Origin')) {
            return $handler->handle($request);
        }

        $originAuthority = self::authority($origin);
        $requestAuthority = $request->getUri()->getAuthority();

        if ($originAuthority !== '' && $requestAuthority !== '' && $originAuthority === $requestAuthority) {
            return $handler->handle($request);
        }

        if ($this->trusts($origin)) {
            return $handler->handle($request);
        }

        return ErrorResponse::create(403, self::REJECTED_MESSAGE);
    }

    private function trusts(string $origin): bool
    {
        $normalised = self::normalise($origin);

        return $normalised !== null && isset($this->trustedOrigins[$normalised]);
    }

    /**
     * `scheme://authority` for a bare origin, or null for anything else.
     */
    private static function normalise(string $origin): ?string
    {
        try {
            $uri = new Uri($origin);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (
            $uri->getScheme() === ''
            || $uri->getHost() === ''
            || $uri->getUserInfo() !== ''
            || $uri->getPath() !== ''
            || $uri->getQuery() !== ''
            || $uri->getFragment() !== ''
        ) {
            return null;
        }

        return $uri->getScheme() . '://' . $uri->getAuthority();
    }

    /**
     * The authority of a parsable `Origin`, or the empty string.
     */
    private static function authority(string $origin): string
    {
        try {
            return (new Uri($origin))->getAuthority();
        } catch (InvalidArgumentException) {
            return '';
        }
    }
}
