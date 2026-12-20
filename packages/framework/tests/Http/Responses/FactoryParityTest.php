<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Responses;

use Closure;
use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Middleware\SecurityHeadersMiddleware;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\Responses\ErrorResponse;
use Kinetis\Http\Responses\HtmlResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\Responses\RedirectResponse;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Each factory builds a BufferedResponse that answers exactly as the
 * Nyholm response it used to build, by the same calls, answers: status,
 * reason phrase, protocol, header names, case, order and values, and
 * body, and its rendered header lines are those headers.
 */
final class FactoryParityTest extends TestCase
{
    private const array CALLER = ['X-B' => '2', 'content-type' => 'text/csv', 'X-A' => ' 1 ', 'location' => '/old'];

    /**
     * @return iterable<string, array{Closure(): ResponseInterface, Closure(): ResponseInterface}>
     */
    public static function factories(): iterable
    {
        foreach (['no caller headers' => [], 'caller headers' => self::CALLER] as $label => $headers) {
            $text = $headers;

            foreach ($text as $name => $_) {
                if (strcasecmp($name, 'Content-Type') === 0) {
                    unset($text[$name]);
                }
            }

            yield "plain text, {$label}" => [
                static fn (): ResponseInterface => PlainTextResponse::create('hello', 201, $headers),
                static fn (): ResponseInterface => new Response(201, [...$text, 'Content-Type' => 'text/plain; charset=utf-8'], 'hello'),
            ];
            yield "json, {$label}" => [
                static fn (): ResponseInterface => JsonResponse::create(['a' => 'é/1'], 200, $headers),
                static fn (): ResponseInterface => new Response(200, [...$text, 'Content-Type' => 'application/json'], json_encode(['a' => 'é/1'], JSON_THROW_ON_ERROR)),
            ];
            yield "html, {$label}" => [
                static fn (): ResponseInterface => HtmlResponse::create('<p>x</p>', 200, $headers),
                static fn (): ResponseInterface => (new Response(200, $headers, '<p>x</p>'))->withHeader('Content-Type', 'text/html; charset=utf-8'),
            ];
            yield "redirect, {$label}" => [
                static fn (): ResponseInterface => RedirectResponse::to('/next ', 303, $headers),
                static fn (): ResponseInterface => (new Response(303, $headers))->withHeader('Location', '/next '),
            ];
            yield "error, {$label}" => [
                static fn (): ResponseInterface => ErrorResponse::create(405, 'no', $headers),
                static fn (): ResponseInterface => new Response(405, [...$headers, 'Content-Type' => 'application/json'], json_encode(['error' => 'no'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            ];
        }
    }

    /**
     * @param Closure(): ResponseInterface $factory
     * @param Closure(): ResponseInterface $nyholm
     */
    #[DataProvider('factories')]
    public function test_a_factory_response_answers_as_the_nyholm_one_did(Closure $factory, Closure $nyholm): void
    {
        self::assertParity($nyholm(), $factory());
    }

    /**
     * After the security headers are added both answer alike, and the
     * factory's response is still one whose lines are current.
     *
     * @param Closure(): ResponseInterface $factory
     * @param Closure(): ResponseInterface $nyholm
     */
    #[DataProvider('factories')]
    public function test_a_factory_response_with_security_headers_answers_as_the_nyholm_one_did(Closure $factory, Closure $nyholm): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config([
            'SECURITY_CSP' => "default-src 'self'",
            'SECURITY_HSTS_MAX_AGE' => '60',
            'SECURITY_FRAME_OPTIONS' => 'SAMEORIGIN',
        ]));
        $through = static fn (Closure $response): ResponseInterface => $middleware->process(
            new ServerRequest('GET', '/'),
            new CallableRequestHandler(static fn (): ResponseInterface => $response()),
        );

        self::assertParity($through($nyholm), $through($factory));
    }

    /**
     * A per-request nonce policy reaches a factory's response through the
     * same one-clone path, with the nonce the handler received.
     */
    public function test_the_nonce_policy_reaches_a_factory_response_with_its_own_nonce(): void
    {
        $middleware = new SecurityHeadersMiddleware(new Config(['SECURITY_CSP' => "script-src 'nonce-{nonce}'"]));
        $nonces = [];
        $responses = [];

        for ($i = 0; $i < 2; $i++) {
            $responses[] = $middleware->process(new ServerRequest('GET', '/'), new CallableRequestHandler(static function ($request) use (&$nonces): ResponseInterface {
                $nonces[] = $request->getAttribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE);

                return HtmlResponse::create('<p>x</p>');
            }));
        }

        self::assertNotSame($nonces[0], $nonces[1]);

        foreach ($responses as $i => $response) {
            self::assertInstanceOf(BufferedResponse::class, $response);
            self::assertSame("script-src 'nonce-{$nonces[$i]}'", $response->getHeaderLine('Content-Security-Policy'));
            self::assertSame(self::render($response), $response->headerLines());
        }
    }

    /**
     * A factory adds its fixed header from prepared parts, a constant; the
     * response holds exactly what the validating constructor builds from
     * the same headers: names, values, wire lines and the case-insensitive
     * lookup that replaces or removes the header.
     *
     * @return iterable<string, array{Closure(): ResponseInterface, Closure(): BufferedResponse}>
     */
    public static function prepared(): iterable
    {
        foreach (['no caller headers' => [], 'caller headers' => ['X-B' => '2', 'X-A' => ' 1 ']] as $label => $headers) {
            yield "plain text, {$label}" => [
                static fn (): ResponseInterface => PlainTextResponse::create('hello', 201, $headers),
                static fn (): BufferedResponse => new BufferedResponse(201, [...$headers, 'Content-Type' => 'text/plain; charset=utf-8'], 'hello'),
            ];
            yield "json, {$label}" => [
                static fn (): ResponseInterface => JsonResponse::create(['a' => 1], 200, $headers),
                static fn (): BufferedResponse => new BufferedResponse(200, [...$headers, 'Content-Type' => 'application/json'], '{"a":1}'),
            ];
            yield "html, {$label}" => [
                static fn (): ResponseInterface => HtmlResponse::create('<p>x</p>', 200, $headers),
                static fn (): BufferedResponse => new BufferedResponse(200, [...$headers, 'Content-Type' => 'text/html; charset=utf-8'], '<p>x</p>'),
            ];
        }

        yield 'error, no caller headers' => [
            static fn (): ResponseInterface => ErrorResponse::create(404, 'no'),
            static fn (): BufferedResponse => new BufferedResponse(404, ['Content-Type' => 'application/json'], '{"error":"no"}'),
        ];
    }

    /**
     * @param Closure(): ResponseInterface $factory
     * @param Closure(): BufferedResponse $validated
     */
    #[DataProvider('prepared')]
    public function test_a_prepared_header_holds_what_the_constructor_builds(Closure $factory, Closure $validated): void
    {
        $expected = $validated();
        $response = $factory();
        self::assertInstanceOf(BufferedResponse::class, $response);

        $view = static fn (BufferedResponse $r): array => [
            $r->getStatusCode(),
            $r->getReasonPhrase(),
            $r->getHeaders(),
            $r->headerLines(),
            $r->headerLines(['content-type' => true]),
            $r->hasHeader('CONTENT-TYPE'),
            $r->getHeaderLine('content-type'),
            $r->contents(),
        ];

        self::assertSame($view($expected), $view($response));
        self::assertSame($view($expected->withHeader('content-TYPE', 'text/csv')), $view($response->withHeader('content-TYPE', 'text/csv')));
        self::assertSame($view($expected->withAddedHeader('CONTENT-type', 'b')), $view($response->withAddedHeader('CONTENT-type', 'b')));
        self::assertSame($view($expected->withoutHeader('CONTENT-TYPE')), $view($response->withoutHeader('CONTENT-TYPE')));
    }

    /**
     * @return iterable<string, array{Closure(): ResponseInterface, string}>
     */
    public static function refused(): iterable
    {
        $name = 'Header name must be an RFC 7230 compatible string';
        $value = 'Header values must be RFC 7230 compatible strings';

        foreach (['name' => [['X A' => '1'], $name], 'value' => [['X-A' => "a\nb"], $value]] as $kind => [$headers, $message]) {
            yield "plain text, caller header {$kind}" => [static fn (): ResponseInterface => PlainTextResponse::create('x', 200, $headers), $message];
            yield "json, caller header {$kind}" => [static fn (): ResponseInterface => JsonResponse::create('x', 200, $headers), $message];
            yield "html, caller header {$kind}" => [static fn (): ResponseInterface => HtmlResponse::create('x', 200, $headers), $message];
            yield "redirect, caller header {$kind}" => [static fn (): ResponseInterface => RedirectResponse::to('/x', 302, $headers), $message];
            yield "error, caller header {$kind}" => [static fn (): ResponseInterface => ErrorResponse::create(405, 'x', $headers), $message];
        }

        yield 'html, caller content-type' => [static fn (): ResponseInterface => HtmlResponse::create('x', 200, ['content-type' => "a\nb"]), $value];
        yield 'redirect, caller location' => [static fn (): ResponseInterface => RedirectResponse::to('/x', 302, ['Location' => "a\nb"]), $value];
        yield 'redirect, url' => [static fn (): ResponseInterface => RedirectResponse::to("/x\n"), $value];
        yield 'redirect, url beside a caller location' => [static fn (): ResponseInterface => RedirectResponse::to("/x\n", 302, ['location' => '/y']), $value];
    }

    /**
     * A caller's header or URL that no response can hold is still
     * refused, with the message the Nyholm response refused it with.
     *
     * @param Closure(): ResponseInterface $refused
     */
    #[DataProvider('refused')]
    public function test_a_caller_header_no_response_can_hold_is_still_refused(Closure $refused, string $message): void
    {
        try {
            $refused();
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    private static function assertParity(ResponseInterface $nyholm, ResponseInterface $factory): void
    {
        self::assertInstanceOf(BufferedResponse::class, $factory);
        self::assertSame(
            [$nyholm->getStatusCode(), $nyholm->getReasonPhrase(), $nyholm->getProtocolVersion(), $nyholm->getHeaders(), (string) $nyholm->getBody()],
            [$factory->getStatusCode(), $factory->getReasonPhrase(), $factory->getProtocolVersion(), $factory->getHeaders(), (string) $factory->getBody()],
        );
        self::assertSame(self::render($nyholm), $factory->headerLines());
    }

    /** The lines a server writes for a response's headers, from getHeaders(). */
    private static function render(ResponseInterface $response): string
    {
        $lines = '';

        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $lines .= "{$name}: {$value}\r\n";
            }
        }

        return $lines;
    }
}
