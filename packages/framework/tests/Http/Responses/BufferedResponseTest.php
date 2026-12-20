<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Responses;

use InvalidArgumentException;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\StringStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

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
