<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use InvalidArgumentException;
use Kinetis\HttpServer\NativeResponse;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class NativeResponseTest extends TestCase
{
    /**
     * Every missing default header is added under its own name and value
     * in one clone; a header the response carries, in any case, keeps its
     * name and values, and the original response is unchanged.
     */
    public function test_default_headers_are_added_only_where_missing_in_one_clone(): void
    {
        $response = new NativeResponse(201, ['x-frame-options' => 'SAMEORIGIN', 'Content-Type' => 'text/plain'], 'body');

        $defaulted = $response->withDefaultHeaders([
            'x-content-type-options' => ['X-Content-Type-Options', 'nosniff'],
            'x-frame-options' => ['X-Frame-Options', 'DENY'],
            'referrer-policy' => ['Referrer-Policy', 'no-referrer'],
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
        self::assertSame($defaulted, $defaulted->withDefaultHeaders(['x-frame-options' => ['X-Frame-Options', 'DENY']]), 'nothing missing, no clone');
    }

    /**
     * Headers this server writes itself are answered like any other but
     * never rendered as lines of their own.
     */
    public function test_framing_headers_are_kept_but_not_rendered(): void
    {
        $response = new NativeResponse(200, ['Content-Length' => '5', 'Transfer-Encoding' => 'chunked', 'connection' => 'close', 'X-A' => '1']);

        self::assertSame(['5'], $response->getHeader('content-length'));
        self::assertSame("X-A: 1\r\n", $response->headerLines());
        self::assertSame('', $response->withoutHeader('X-A')->headerLines());
    }

    /**
     * Refuses what Nyholm's response refuses, with the same reason
     * phrases and status range.
     */
    public function test_it_refuses_and_defaults_what_nyholm_does(): void
    {
        self::assertSame((new Response(299))->getReasonPhrase(), (new NativeResponse(299))->getReasonPhrase());
        self::assertSame((new Response(700))->getReasonPhrase(), (new NativeResponse(700))->getReasonPhrase());
        self::assertSame((new Response())->withStatus(451)->getReasonPhrase(), (new NativeResponse())->withStatus(451)->getReasonPhrase());

        foreach ([
            static fn () => new NativeResponse(200, ['X A' => '1']),
            static fn () => new NativeResponse(200, ['X-A' => "a\r\nb"]),
            static fn () => new NativeResponse(200, ['X-A' => []]),
            static fn () => (new NativeResponse())->withAddedHeader('', 'a'),
            static fn () => (new NativeResponse())->withStatus(600),
            static fn () => (new NativeResponse())->withStatus(200, "O\nK"),
            static fn () => (new NativeResponse())->withProtocolVersion('one'),
        ] as $i => $refused) {
            try {
                $refused();
                self::fail("case {$i} was accepted");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
