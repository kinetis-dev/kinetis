<?php

declare(strict_types=1);

namespace Kinetis\Http\Middleware;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Response security headers, registered unconditionally as the
 * outermost global middleware by Kernel, the same "costs nothing when
 * nothing's wrong, closes a real gap when something does" reasoning
 * RequestBodyMiddleware already uses.
 *
 * Outside ExceptionHandlerMiddleware rather than inside it, one of the
 * two deliberate exceptions to that class otherwise being outermost
 * (a registered CorsMiddleware is the other): a 500 it generates is
 * still a response a browser interprets, and headers have to reach it
 * too. Configuration is read once at construction and stripped of
 * CR/LF (a header value carrying either would both throw and be a
 * header injection), so no configured value can make process() fail:
 * it only sets headers, and a substituted base64 nonce carries neither
 * character.
 *
 * Two tiers, split by what breaks when the value is wrong:
 *
 * `X-Content-Type-Options`, `X-Frame-Options`, and `Referrer-Policy`
 * are sent by default. Nothing legitimate depends on content sniffing,
 * on being framed, or on leaking a full referrer cross-origin, so a
 * secure default costs an application nothing and protects one that
 * never thought about it.
 *
 * A Content-Security-Policy, a Permissions-Policy, HSTS, and the three
 * cross-origin policies are sent only when configured. Each of them
 * breaks a working application when it is wrong: a policy that omits a
 * real dependency blocks it, HSTS on the wrong host is not quickly
 * reversible, and the cross-origin three each sever something the web
 * allows by default:
 *
 * - `Cross-Origin-Opener-Policy` cuts the `window.opener` link, which is
 *   how an OAuth or payment popup reports back. `same-origin-allow-popups`
 *   keeps popups this application opens; `same-origin` also severs the
 *   link when one of its own pages *is* the popup, which is the identity
 *   provider case.
 * - `Cross-Origin-Resource-Policy: same-origin` stops other origins
 *   embedding this application's responses, including images and fonts
 *   they legitimately embed today. It does not affect a CORS request, so
 *   an API consumed through {@see CorsMiddleware} is unaffected.
 * - `Cross-Origin-Embedder-Policy: require-corp` demands that every
 *   cross-origin subresource opt in, and blocks each one that has not.
 *   It is the prerequisite for cross-origin isolation and the most
 *   disruptive of the three.
 *
 * A configured Content-Security-Policy may carry the literal `{nonce}`.
 * Each request then gets one fresh random nonce: every placeholder in
 * the header becomes it, and the handler receives it as the
 * NONCE_ATTRIBUTE request attribute to write into an inline script's
 * `nonce` attribute. The nonce lives only in that request and its
 * response; this application-scoped instance never holds one. A policy
 * without the placeholder costs no randomness and adds no attribute.
 *
 * A header already present on the response is never replaced, so a
 * single route can set its own policy and keep it.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /**
     * The request attribute carrying this request's CSP nonce, present
     * only when the configured policy contains NONCE_PLACEHOLDER.
     */
    public const string NONCE_ATTRIBUTE = 'kinetis.csp-nonce';

    private const string NONCE_PLACEHOLDER = '{nonce}';

    private const string CSP = 'Content-Security-Policy';

    /**
     * Any of the configurable values set to this, in any case, since
     * the valid values of these headers are conventionally uppercase
     * and `OFF` would otherwise be sent verbatim as an invalid header,
     * silently disabling the protection while looking configured.
     */
    private const string DISABLED = 'off';

    /** @var array<string, string> */
    private readonly array $headers;

    /** The configured policy, only when it contains NONCE_PLACEHOLDER. */
    private readonly ?string $nonceCsp;

    public function __construct(Config $config)
    {
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $optional = [
            'X-Frame-Options' => $config->string('SECURITY_FRAME_OPTIONS', 'DENY'),
            'Referrer-Policy' => $config->string('SECURITY_REFERRER_POLICY', 'strict-origin-when-cross-origin'),
            self::CSP => $config->string('SECURITY_CSP', ''),
            'Permissions-Policy' => $config->string('SECURITY_PERMISSIONS_POLICY', ''),
            'Strict-Transport-Security' => self::hsts($config),
            'Cross-Origin-Opener-Policy' => $config->string('SECURITY_COOP', ''),
            'Cross-Origin-Resource-Policy' => $config->string('SECURITY_CORP', ''),
            'Cross-Origin-Embedder-Policy' => $config->string('SECURITY_COEP', ''),
        ];

        foreach ($optional as $name => $value) {
            $clean = self::sanitize($value);

            if ($clean !== '' && \strcasecmp($clean, self::DISABLED) !== 0) {
                $headers[$name] = $clean;
            }
        }

        $this->headers = $headers;
        $csp = $headers[self::CSP] ?? '';
        $this->nonceCsp = \str_contains($csp, self::NONCE_PLACEHOLDER) ? $csp : null;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $headers = $this->headers;

        if ($this->nonceCsp !== null) {
            $nonce = \base64_encode(\random_bytes(16));
            $headers[self::CSP] = \str_replace(self::NONCE_PLACEHOLDER, $nonce, $this->nonceCsp);
            $request = $request->withAttribute(self::NONCE_ATTRIBUTE, $nonce);
        }

        $response = $handler->handle($request);
        $missing = [];

        foreach ($headers as $name => $value) {
            if (!$response->hasHeader($name)) {
                $missing[$name] = $value;
            }
        }

        if ($missing === []) {
            return $response;
        }

        // PSR-7 adds one header per clone. A Nyholm response holds nothing
        // but what its accessors return, so it is rebuilt once with every
        // missing header instead; none of them is present in any case,
        // so the union cannot merge two spellings of one name. Any other
        // implementation, a subclass included, may carry more state than
        // PSR-7 exposes and goes through withHeader().
        if ($response::class === Response::class) {
            return new Response(
                $response->getStatusCode(),
                $response->getHeaders() + $missing,
                $response->getBody(),
                $response->getProtocolVersion(),
                $response->getReasonPhrase(),
            );
        }

        foreach ($missing as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * Sent whenever a max-age is configured, without checking the
     * request's own scheme: a browser is required to ignore HSTS
     * received over a non-secure transport (RFC 6797), so there is
     * nothing to guard against, and a scheme check would misfire
     * anyway behind a proxy that terminates TLS.
     */
    private static function hsts(Config $config): string
    {
        $maxAge = $config->intOrNull('SECURITY_HSTS_MAX_AGE');

        // Absent (unset, or blank, which Config reads as unset) is the
        // only thing that omits the header.
        if ($maxAge === null) {
            return '';
        }

        // A negative max-age has no RFC 6797 meaning and is a
        // misconfiguration, not a way to switch HSTS off.
        if ($maxAge < 0) {
            throw new InvalidArgumentException("SECURITY_HSTS_MAX_AGE must not be negative, got {$maxAge}.");
        }

        // An explicit 0 is RFC 6797's policy withdrawal: it tells a
        // browser to drop the policy it has cached for this host, which
        // it can only do if the header reaches it. A withdrawal carries
        // no directives: includeSubDomains and preload qualify a policy
        // being set.
        if ($maxAge === 0) {
            return 'max-age=0';
        }

        $value = 'max-age=' . $maxAge;

        if ($config->bool('SECURITY_HSTS_INCLUDE_SUBDOMAINS', true)) {
            $value .= '; includeSubDomains';
        }

        if ($config->bool('SECURITY_HSTS_PRELOAD', false)) {
            $value .= '; preload';
        }

        return $value;
    }

    private static function sanitize(string $value): string
    {
        return \trim(\str_replace(["\r", "\n"], '', $value));
    }
}
