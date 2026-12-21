<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Responses;

use InvalidArgumentException;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\StringStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class BufferedResponseTest extends TestCase
{
    /**
     * Every missing default header is added under its own name and value
     * in one clone; a header the response carries, in any case, keeps its
     * name and values, and the original response is unchanged.
     */
    public function test_default_headers_are_added_only_where_missing_in_one_clone(): void
    {
        $response = new BufferedResponse(201, ['x-frame-options' => 'SAMEORIGIN', 'Content-Type' => 'text/plain'], 'body');

        $defaulted = $response->withDefaultHeaders([
            'x-content-type-options' => ['X-Content-Type-Options', 'nosniff', "X-Content-Type-Options: nosniff\r\n"],
            'x-frame-options' => ['X-Frame-Options', 'DENY', "X-Frame-Options: DENY\r\n"],
            'referrer-policy' => ['Referrer-Policy', 'no-referrer', "Referrer-Policy: no-referrer\r\n"],
        ]);

        self::assertNotSame($response, $defaulted);
        self::assertSame(['x-frame-options' => ['SAMEORIGIN'], 'Content-Type' => ['text/plain']], $response->getHeaders());
        self::assertSame([
            'x-frame-options' => ['SAMEORIGIN'],
            'Content-Type' => ['text/plain'],
            'X-Content-Type-Options' => ['nosniff'],
            'Referrer-Policy' => ['no-referrer'],
        ], $defaulted->getHeaders());
        self::assertSame("x-frame-options: SAMEORIGIN\r\nContent-Type: text/plain\r\nX-Content-Type-Options: nosniff\r\nReferrer-Policy: no-referrer\r\n", $defaulted->headerLines());
        self::assertSame([201, 'Created', 'body'], [$defaulted->getStatusCode(), $defaulted->getReasonPhrase(), (string) $defaulted->getBody()]);
        self::assertSame($defaulted, $defaulted->withDefaultHeaders(['x-frame-options' => ['X-Frame-Options', 'DENY', "X-Frame-Options: DENY\r\n"]]), 'nothing missing, no clone');
    }

    /**
     * A block sharing no name with the response is taken whole, in its
     * own order, after the response's own headers.
     */
    public function test_a_block_with_no_name_in_common_is_added_whole(): void
    {
        $response = new BufferedResponse(200, ['Content-Type' => 'text/plain'], 'body');

        $defaulted = $response->withDefaultHeaders(self::DEFAULTS);

        self::assertNotSame($response, $defaulted);
        self::assertSame(['Content-Type' => ['text/plain']], $response->getHeaders());
        self::assertSame(
            "Content-Type: text/plain\r\nX-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\nReferrer-Policy: no-referrer\r\n",
            $defaulted->headerLines(),
        );
        self::assertSame([
            'Content-Type' => ['text/plain'],
            'X-Content-Type-Options' => ['nosniff'],
            'X-Frame-Options' => ['DENY'],
            'Referrer-Policy' => ['no-referrer'],
        ], $defaulted->getHeaders());
    }

    /**
     * One header of a second block collides with a default the first
     * block left held and unfolded: the held one keeps its value, and only
     * the rest of the second block is added.
     */
    public function test_a_block_colliding_with_a_held_default_keeps_the_held_one(): void
    {
        $response = new BufferedResponse(200, ['Content-Type' => 'text/plain'], 'body')
            ->withDefaultHeaders(['x-frame-options' => ['X-Frame-Options', 'DENY', "X-Frame-Options: DENY\r\n"]]);

        $defaulted = $response->withDefaultHeaders([
            'x-frame-options' => ['X-Frame-Options', 'SAMEORIGIN', "X-Frame-Options: SAMEORIGIN\r\n"],
            'referrer-policy' => ['Referrer-Policy', 'no-referrer', "Referrer-Policy: no-referrer\r\n"],
        ]);

        self::assertSame(
            "Content-Type: text/plain\r\nX-Frame-Options: DENY\r\nReferrer-Policy: no-referrer\r\n",
            $defaulted->headerLines(),
        );
        self::assertSame(['DENY'], $defaulted->getHeader('x-frame-options'));
        self::assertSame("Content-Type: text/plain\r\nX-Frame-Options: DENY\r\n", $response->headerLines());
        self::assertSame(
            $response,
            $response->withDefaultHeaders(['x-frame-options' => ['X-Frame-Options', 'SAMEORIGIN', "X-Frame-Options: SAMEORIGIN\r\n"]]),
            'every name already held, no clone',
        );
    }

    /**
     * One header of the block collides with the response's own, set under
     * another case: the response's own keeps its name and value.
     */
    public function test_a_block_colliding_with_an_own_header_keeps_the_own_one(): void
    {
        $response = new BufferedResponse(200, ['X-FRAME-Options' => 'SAMEORIGIN'], 'body');

        $defaulted = $response->withDefaultHeaders(self::DEFAULTS);

        self::assertSame(
            "X-FRAME-Options: SAMEORIGIN\r\nX-Content-Type-Options: nosniff\r\nReferrer-Policy: no-referrer\r\n",
            $defaulted->headerLines(),
        );
        self::assertSame(['SAMEORIGIN'], $defaulted->getHeader('X-Frame-Options'));
    }

    private const array DEFAULTS = [
        'x-content-type-options' => ['X-Content-Type-Options', 'nosniff', "X-Content-Type-Options: nosniff\r\n"],
        'x-frame-options' => ['X-Frame-Options', 'DENY', "X-Frame-Options: DENY\r\n"],
        'referrer-policy' => ['Referrer-Policy', 'no-referrer', "Referrer-Policy: no-referrer\r\n"],
    ];

    /**
     * @return iterable<string, array{\Closure(ResponseInterface): ResponseInterface}>
     */
    public static function editsAfterTheDefaults(): iterable
    {
        yield 'none' => [static fn (ResponseInterface $r): ResponseInterface => $r];
        yield 'a default replaced' => [static fn (ResponseInterface $r): ResponseInterface => $r->withHeader('x-frame-options', 'SAMEORIGIN')];
        yield 'a default appended to' => [static fn (ResponseInterface $r): ResponseInterface => $r->withAddedHeader('X-CONTENT-TYPE-OPTIONS', 'more')];
        yield 'a default removed' => [static fn (ResponseInterface $r): ResponseInterface => $r->withoutHeader('Referrer-policy')];
        yield 'an absent header removed' => [static fn (ResponseInterface $r): ResponseInterface => $r->withoutHeader('X-Absent')];
        yield 'an own header removed' => [static fn (ResponseInterface $r): ResponseInterface => $r->withoutHeader('content-type')];
        yield 'a new header' => [static fn (ResponseInterface $r): ResponseInterface => $r->withHeader('X-New', '1')->withAddedHeader('x-new', '2')];
        yield 'more defaults' => [static fn (ResponseInterface $r): ResponseInterface => self::defaults($r, [
            'x-frame-options' => ['X-Frame-Options', 'SAMEORIGIN', "X-Frame-Options: SAMEORIGIN\r\n"],
            'permissions-policy' => ['Permissions-Policy', 'camera=()', "Permissions-Policy: camera=()\r\n"],
        ])];
        yield 'status, protocol and body' => [static fn (ResponseInterface $r): ResponseInterface => $r->withStatus(299, 'Fine')->withProtocolVersion('1.0')->withBody(new StringStream('new'))];
    }

    /**
     * A response given the default headers answers every header accessor,
     * and writes the lines, the Nyholm response the same calls build
     * answers, before and after any later edit, and the response it was
     * given them from is unchanged.
     *
     * @param \Closure(ResponseInterface): ResponseInterface $edit
     */
    #[DataProvider('editsAfterTheDefaults')]
    public function test_a_defaulted_response_answers_as_one_given_each_header_by_hand(\Closure $edit): void
    {
        $headers = ['x-frame-options' => 'SAMEORIGIN', 'Content-Type' => 'text/plain', 'Connection' => 'close'];
        $response = new BufferedResponse(201, $headers, 'body');
        $native = self::defaults($response, self::DEFAULTS);
        $nyholm = self::defaults(new Response(201, $headers, 'body'), self::DEFAULTS);

        // getHeaders() is asked last: listing every header may fold the
        // defaults into the response's own tables.
        foreach ([[$native, $nyholm], [$edit(self::defaults($response, self::DEFAULTS)), $edit($nyholm)]] as [$actual, $expected]) {
            self::assertInstanceOf(BufferedResponse::class, $actual);

            foreach (['X-Frame-Options', 'x-content-type-options', 'REFERRER-POLICY', 'Permissions-Policy', 'content-type', 'X-NEW', 'X-Absent'] as $name) {
                self::assertSame($expected->hasHeader($name), $actual->hasHeader($name), $name);
                self::assertSame($expected->hasHeader($name), $actual->carries(strtolower($name)), $name);
                self::assertSame($expected->getHeader($name), $actual->getHeader($name), $name);
                self::assertSame($expected->getHeaderLine($name), $actual->getHeaderLine($name), $name);
            }

            $lines = '';
            $framed = '';

            foreach ($expected->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    $lines .= "{$name}: {$value}\r\n";
                    $framed .= strtolower((string) $name) === 'connection' ? '' : "{$name}: {$value}\r\n";
                }
            }

            self::assertSame($lines, $actual->headerLines());
            self::assertSame($framed, $actual->headerLines(['connection' => true]));
            self::assertSame([$expected->getStatusCode(), $expected->getReasonPhrase(), $expected->getProtocolVersion(), (string) $expected->getBody()], [$actual->getStatusCode(), $actual->getReasonPhrase(), $actual->getProtocolVersion(), $actual->contents()]);
            self::assertSame($expected->getHeaders(), $actual->getHeaders());
            self::assertSame($lines, $actual->headerLines(), 'the same lines once listed');
        }

        self::assertSame(['x-frame-options' => ['SAMEORIGIN'], 'Content-Type' => ['text/plain'], 'Connection' => ['close']], $response->getHeaders());
        self::assertSame("x-frame-options: SAMEORIGIN\r\nContent-Type: text/plain\r\nConnection: close\r\n", $response->headerLines());
    }

    /**
     * $headers added to $response where missing: in one call for a
     * BufferedResponse, one withHeader() each for any other.
     *
     * @param array<string, array{string, string, string}> $headers
     */
    private static function defaults(ResponseInterface $response, array $headers): ResponseInterface
    {
        if ($response instanceof BufferedResponse) {
            return $response->withDefaultHeaders($headers);
        }

        foreach ($headers as [$name, $value]) {
            $response = $response->hasHeader($name) ? $response : $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * The names a server writes itself are answered like any other header
     * and left out of the lines only when the server asks.
     */
    public function test_header_lines_leave_out_only_the_names_asked_for(): void
    {
        $response = new BufferedResponse(200, ['Content-Length' => '5', 'X-A' => ['1', '2'], 'connection' => 'close']);
        $framing = ['content-length' => true, 'transfer-encoding' => true, 'connection' => true];

        self::assertSame(['5'], $response->getHeader('content-length'));
        self::assertSame("Content-Length: 5\r\nX-A: 1\r\nX-A: 2\r\nconnection: close\r\n", $response->headerLines());
        self::assertSame("X-A: 1\r\nX-A: 2\r\n", $response->headerLines($framing));
        self::assertSame("X-A: 1\r\nX-A: 2\r\n", $response->withoutHeader('Content-Length')->withoutHeader('Connection')->headerLines($framing));
        self::assertSame('', $response->withoutHeader('X-A')->headerLines($framing));
    }

    /**
     * Refuses what Nyholm's response refuses, with the same reason
     * phrases and status range.
     */
    public function test_it_refuses_and_defaults_what_nyholm_does(): void
    {
        self::assertSame((new Response(299))->getReasonPhrase(), (new BufferedResponse(299))->getReasonPhrase());
        self::assertSame((new Response(700))->getReasonPhrase(), (new BufferedResponse(700))->getReasonPhrase());
        self::assertSame((new Response())->withStatus(451)->getReasonPhrase(), (new BufferedResponse())->withStatus(451)->getReasonPhrase());

        foreach ([
            static fn () => new BufferedResponse(200, ['X A' => '1']),
            static fn () => new BufferedResponse(200, ['X-A' => "a\r\nb"]),
            static fn () => new BufferedResponse(200, ['X-A' => []]),
            static fn () => (new BufferedResponse())->withAddedHeader('', 'a'),
            static fn () => (new BufferedResponse())->withStatus(600),
            static fn () => (new BufferedResponse())->withStatus(200, "O\nK"),
            static fn () => (new BufferedResponse())->withProtocolVersion('one'),
        ] as $i => $refused) {
            try {
                $refused();
                self::fail("case {$i} was accepted");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * contents() answers with the body the response carries: the one it
     * was built with, a replacement, a stream written to, and the whole of
     * one already read.
     */
    public function test_contents_is_the_body_the_response_carries(): void
    {
        $response = new BufferedResponse(200, [], 'built');
        self::assertSame('built', $response->contents());
        self::assertSame('other', $response->withBody(new StringStream('other'))->contents());

        $response->getBody()->getContents();
        self::assertSame('built', $response->contents(), 'a stream read to its end');

        $response->getBody()->write('!');
        self::assertSame('built!', $response->contents(), 'a stream written to');
    }
}
