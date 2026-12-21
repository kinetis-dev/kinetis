<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use Kinetis\Config\Config;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Middleware\SecurityHeadersMiddleware;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\StringStream;
use Kinetis\Tests\Http\Fixtures\DefaultHeadersResponse;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    public function test_sends_the_default_headers_with_no_configuration(): void
    {
        $response = self::process([]);

        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
    }

    /**
     * A BufferedResponse gets the default headers after its own, in the
     * configured order and case, and its wire lines say the same.
     */
    public function test_a_buffered_response_gets_the_default_headers_in_order_with_their_lines(): void
    {
        $response = self::process(
            ['SECURITY_CSP' => "script-src 'nonce-{nonce}'"],
            handler: static fn (): ResponseInterface => new BufferedResponse(200, ['Content-Type' => 'text/plain']),
        );

        self::assertInstanceOf(BufferedResponse::class, $response);
        $csp = $response->getHeaderLine('Content-Security-Policy');
        self::assertMatchesRegularExpression("~^script-src 'nonce-[A-Za-z0-9+/]{22}=='$~D", $csp);
        self::assertSame([
            'Content-Type' => ['text/plain'],
            'X-Content-Type-Options' => ['nosniff'],
            'X-Frame-Options' => ['DENY'],
            'Referrer-Policy' => ['strict-origin-when-cross-origin'],
            'Content-Security-Policy' => [$csp],
        ], $response->getHeaders());
        self::assertSame(
            "Content-Type: text/plain\r\nX-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\n"
            . "Referrer-Policy: strict-origin-when-cross-origin\r\nContent-Security-Policy: {$csp}\r\n",
            $response->headerLines(),
        );
    }

    public function test_the_breaking_headers_are_not_sent_unless_configured(): void
    {
        $response = self::process([]);

        self::assertFalse($response->hasHeader('Content-Security-Policy'));
        self::assertFalse($response->hasHeader('Permissions-Policy'));
        self::assertFalse($response->hasHeader('Strict-Transport-Security'));
        self::assertFalse($response->hasHeader('Cross-Origin-Opener-Policy'));
        self::assertFalse($response->hasHeader('Cross-Origin-Resource-Policy'));
        self::assertFalse($response->hasHeader('Cross-Origin-Embedder-Policy'));
    }

    /**
     * Each of the three severs something the web allows by default
     * (opener access, cross-origin embedding, un-opted-in subresources),
     * so each is sent only on request, and verbatim.
     */
    public function test_the_cross_origin_policies_are_sent_when_configured(): void
    {
        $response = self::process([
            'SECURITY_COOP' => 'same-origin-allow-popups',
            'SECURITY_CORP' => 'same-origin',
            'SECURITY_COEP' => 'require-corp',
        ]);

        self::assertSame('same-origin-allow-popups', $response->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertSame('require-corp', $response->getHeaderLine('Cross-Origin-Embedder-Policy'));
    }

    public function test_a_cross_origin_policy_set_to_off_is_omitted(): void
    {
        $response = self::process(['SECURITY_COOP' => 'OFF']);

        self::assertFalse($response->hasHeader('Cross-Origin-Opener-Policy'));
    }

    public function test_a_configured_policy_is_sent(): void
    {
        $response = self::process([
            'SECURITY_CSP' => "default-src 'self'",
            'SECURITY_PERMISSIONS_POLICY' => 'geolocation=()',
        ]);

        self::assertSame("default-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertSame('geolocation=()', $response->getHeaderLine('Permissions-Policy'));
    }

    public function test_a_default_header_can_be_turned_off(): void
    {
        $response = self::process([
            'SECURITY_FRAME_OPTIONS' => 'off',
            'SECURITY_REFERRER_POLICY' => 'off',
        ]);

        self::assertFalse($response->hasHeader('X-Frame-Options'));
        self::assertFalse($response->hasHeader('Referrer-Policy'));
        // Never configurable: nothing legitimate depends on sniffing.
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
    }

    public function test_an_empty_value_keeps_the_default_header(): void
    {
        $response = self::process([
            'SECURITY_FRAME_OPTIONS' => '',
            'SECURITY_REFERRER_POLICY' => '',
        ]);

        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
    }

    public function test_hsts_is_assembled_from_its_parts(): void
    {
        self::assertSame(
            'max-age=31536000; includeSubDomains',
            self::process(['SECURITY_HSTS_MAX_AGE' => '31536000'])->getHeaderLine('Strict-Transport-Security'),
        );

        self::assertSame(
            'max-age=600',
            self::process([
                'SECURITY_HSTS_MAX_AGE' => '600',
                'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'false',
            ])->getHeaderLine('Strict-Transport-Security'),
        );

        self::assertSame(
            'max-age=600; includeSubDomains; preload',
            self::process([
                'SECURITY_HSTS_MAX_AGE' => '600',
                'SECURITY_HSTS_PRELOAD' => 'true',
            ])->getHeaderLine('Strict-Transport-Security'),
        );
    }

    public function test_an_explicit_zero_hsts_max_age_withdraws_the_policy(): void
    {
        // RFC 6797's withdrawal value: a browser drops the policy it has
        // cached for this host, so the header has to be sent. The
        // directives that qualify a policy being set are left off.
        self::assertSame(
            'max-age=0',
            self::process([
                'SECURITY_HSTS_MAX_AGE' => '0',
                'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'true',
                'SECURITY_HSTS_PRELOAD' => 'true',
            ])->getHeaderLine('Strict-Transport-Security'),
        );
    }

    public function test_an_absent_hsts_max_age_sends_no_header(): void
    {
        // The other side of the withdrawal case: an application that says
        // nothing about HSTS leaves whatever a browser already cached
        // alone. Blank is unset, per Config.
        self::assertFalse(self::process([])->hasHeader('Strict-Transport-Security'));
        self::assertFalse(self::process(['SECURITY_HSTS_MAX_AGE' => ''])->hasHeader('Strict-Transport-Security'));
    }

    public function test_a_negative_hsts_max_age_throws_rather_than_being_silently_disabled(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SECURITY_HSTS_MAX_AGE must not be negative');

        self::process(['SECURITY_HSTS_MAX_AGE' => '-1']);
    }

    /**
     * Sent over a plain-HTTP request too: a browser is required to
     * ignore HSTS from a non-secure transport, and a scheme check would
     * suppress it behind a TLS-terminating proxy, where it is wanted.
     */
    public function test_hsts_is_sent_regardless_of_the_request_scheme(): void
    {
        $response = self::process(
            ['SECURITY_HSTS_MAX_AGE' => '600'],
            new ServerRequest('GET', 'http://example.test/'),
        );

        self::assertSame('max-age=600; includeSubDomains', $response->getHeaderLine('Strict-Transport-Security'));
    }

    public function test_a_header_the_response_already_set_is_left_alone(): void
    {
        $response = self::process(
            ['SECURITY_CSP' => "default-src 'self'"],
            handler: static fn (): ResponseInterface => new Response(200, [
                'Content-Security-Policy' => "default-src 'self' https://cdn.example.test",
            ]),
        );

        self::assertSame(
            "default-src 'self' https://cdn.example.test",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    /**
     * Adding the missing headers keeps everything else about the
     * response: status, reason, protocol, its own headers in
     * order, and the very body instance a handler may still hold.
     */
    public function test_adding_the_defaults_keeps_everything_else_about_the_response(): void
    {
        $body = new StringStream('tea');

        $response = self::process(
            [],
            handler: static fn (): ResponseInterface => new Response(418, ['X-App' => ['a', 'b'], 'x-frame-options' => 'SAMEORIGIN'], $body, '2', 'Short'),
        );

        self::assertSame(418, $response->getStatusCode());
        self::assertSame('Short', $response->getReasonPhrase());
        self::assertSame('2', $response->getProtocolVersion());
        self::assertSame($body, $response->getBody());
        self::assertSame([
            'X-App' => ['a', 'b'],
            'x-frame-options' => ['SAMEORIGIN'],
            'X-Content-Type-Options' => ['nosniff'],
            'Referrer-Policy' => ['strict-origin-when-cross-origin'],
        ], $response->getHeaders());
    }

    public function test_a_response_carrying_every_header_is_returned_as_it_is(): void
    {
        $own = new Response(200, [
            'x-content-type-options' => 'nosniff',
            'X-FRAME-OPTIONS' => 'SAMEORIGIN',
            'Referrer-Policy' => 'no-referrer',
        ]);

        self::assertSame($own, self::process([], handler: static fn (): ResponseInterface => $own));
    }

    public function test_the_nonce_placeholder_is_replaced_with_the_nonce_the_handler_receives(): void
    {
        $seen = null;
        $response = self::process(
            ['SECURITY_CSP' => "script-src 'nonce-{nonce}'"],
            handler: static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = $request->getAttribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE);

                return new Response(200);
            },
        );

        self::assertIsString($seen);
        self::assertSame(16, \strlen((string) \base64_decode($seen, true)));
        self::assertSame("script-src 'nonce-{$seen}'", $response->getHeaderLine('Content-Security-Policy'));
    }

    public function test_every_placeholder_in_one_policy_receives_the_same_nonce(): void
    {
        $response = self::process(['SECURITY_CSP' => "script-src 'nonce-{nonce}'; style-src 'nonce-{nonce}'"]);

        self::assertMatchesRegularExpression(
            "~^script-src 'nonce-([A-Za-z0-9+/]{22}==)'; style-src 'nonce-\\1'$~",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    /**
     * One middleware instance serves every request of a persistent
     * worker, so the nonce is drawn per request and never kept on it.
     */
    public function test_each_request_receives_a_fresh_nonce(): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config(['SECURITY_CSP' => "script-src 'nonce-{nonce}'"]));
        $nonces = [];
        $handler = new CallableRequestHandler(static function (ServerRequestInterface $request) use (&$nonces): ResponseInterface {
            $nonces[] = $request->getAttribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE);

            return new Response(200);
        });

        $first = $middleware->process(new ServerRequest('GET', 'https://example.test/'), $handler);
        $second = $middleware->process(new ServerRequest('GET', 'https://example.test/'), $handler);

        self::assertNotSame($nonces[0], $nonces[1]);
        self::assertSame("script-src 'nonce-{$nonces[0]}'", $first->getHeaderLine('Content-Security-Policy'));
        self::assertSame("script-src 'nonce-{$nonces[1]}'", $second->getHeaderLine('Content-Security-Policy'));
    }

    public function test_a_policy_without_the_placeholder_attaches_no_nonce(): void
    {
        $attributes = null;
        self::process(
            ['SECURITY_CSP' => "script-src 'self'"],
            handler: static function (ServerRequestInterface $request) use (&$attributes): ResponseInterface {
                $attributes = $request->getAttributes();

                return new Response(200);
            },
        );

        self::assertSame([], $attributes);
    }

    public function test_a_response_policy_still_wins_over_a_nonce_policy(): void
    {
        $response = self::process(
            ['SECURITY_CSP' => "script-src 'nonce-{nonce}'"],
            handler: static fn (): ResponseInterface => new Response(200, ['Content-Security-Policy' => "default-src 'none'"]),
        );

        self::assertSame("default-src 'none'", $response->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * A CR or LF in a configured value would both throw inside
     * withHeader() and be a header injection. Stripped at construction,
     * so process() cannot fail on it.
     */
    public function test_a_value_carrying_a_line_break_is_stripped_rather_than_thrown_on(): void
    {
        $response = self::process([
            'SECURITY_CSP' => "default-src 'self'\r\nX-Injected: yes",
        ]);

        self::assertSame("default-src 'self'X-Injected: yes", $response->getHeaderLine('Content-Security-Policy'));
        self::assertFalse($response->hasHeader('X-Injected'));
    }

    public function test_only_the_missing_headers_are_added_and_those_differing_in_case_are_untouched(): void
    {
        $response = self::process(
            ['SECURITY_CSP' => "default-src 'self'", 'SECURITY_COOP' => 'same-origin'],
            handler: static fn (): ResponseInterface => new Response(200, [
                'content-SECURITY-policy' => "default-src 'none'",
                'x-Frame-Options' => 'SAMEORIGIN',
            ]),
        );

        self::assertSame([
            'content-SECURITY-policy' => ["default-src 'none'"],
            'x-Frame-Options' => ['SAMEORIGIN'],
            'X-Content-Type-Options' => ['nosniff'],
            'Referrer-Policy' => ['strict-origin-when-cross-origin'],
            'Cross-Origin-Opener-Policy' => ['same-origin'],
        ], $response->getHeaders());
    }

    public function test_a_value_no_header_can_carry_fails_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The configured Content-Security-Policy value carries a character a header value cannot hold.');

        new SecurityHeadersMiddleware(new Config(['SECURITY_CSP' => "default-src 'self'\x01"]));
    }

    public function test_surrounding_whitespace_is_trimmed_from_a_configured_value(): void
    {
        $response = self::process(['SECURITY_CSP' => "  default-src 'self'  "]);

        self::assertSame("default-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
    }

    /**
     * A response that can add default headers in one clone receives every
     * configured header, under its own name and with this request's
     * nonce, through one call and no withHeader(); a header it already
     * carries keeps its own case and value.
     */
    public function test_a_default_headers_response_receives_every_header_in_one_call(): void
    {
        $calls = new \ArrayObject();
        $nonce = null;
        $response = self::process(
            ['SECURITY_CSP' => "script-src 'nonce-{nonce}'", 'SECURITY_HSTS_MAX_AGE' => '60'],
            handler: static function (ServerRequestInterface $request) use ($calls, &$nonce): ResponseInterface {
                $nonce = $request->getAttribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE);

                return new DefaultHeadersResponse($calls, ['x-frame-options' => 'SAMEORIGIN']);
            },
        );

        self::assertIsString($nonce);
        self::assertSame([[
            'withDefaultHeaders',
            [
                'x-content-type-options' => ['X-Content-Type-Options', 'nosniff', "X-Content-Type-Options: nosniff\r\n"],
                'x-frame-options' => ['X-Frame-Options', 'DENY', "X-Frame-Options: DENY\r\n"],
                'referrer-policy' => ['Referrer-Policy', 'strict-origin-when-cross-origin', "Referrer-Policy: strict-origin-when-cross-origin\r\n"],
                'content-security-policy' => ['Content-Security-Policy', "script-src 'nonce-{$nonce}'", "Content-Security-Policy: script-src 'nonce-{$nonce}'\r\n"],
                'strict-transport-security' => ['Strict-Transport-Security', 'max-age=60; includeSubDomains', "Strict-Transport-Security: max-age=60; includeSubDomains\r\n"],
            ],
            "X-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\nReferrer-Policy: strict-origin-when-cross-origin\r\n"
                . "Content-Security-Policy: script-src 'nonce-{$nonce}'\r\nStrict-Transport-Security: max-age=60; includeSubDomains\r\n",
        ]], $calls->getArrayCopy());
        self::assertSame([
            'x-frame-options' => ['SAMEORIGIN'],
            'X-Content-Type-Options' => ['nosniff'],
            'Referrer-Policy' => ['strict-origin-when-cross-origin'],
            'Content-Security-Policy' => ["script-src 'nonce-{$nonce}'"],
            'Strict-Transport-Security' => ['max-age=60; includeSubDomains'],
        ], $response->getHeaders());
    }

    /**
     * @param array<string, string> $config
     * @param ?callable(ServerRequestInterface): ResponseInterface $handler
     */
    private static function process(
        array $config,
        ?ServerRequestInterface $request = null,
        ?callable $handler = null,
    ): ResponseInterface {
        return new SecurityHeadersMiddleware(new Config($config))->process(
            $request ?? new ServerRequest('GET', 'https://example.test/'),
            new CallableRequestHandler($handler ?? static fn (): ResponseInterface => new Response(200)),
        );
    }
}
