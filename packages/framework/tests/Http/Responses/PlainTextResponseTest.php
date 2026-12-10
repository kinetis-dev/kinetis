<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Responses;

use Kinetis\Http\Responses\PlainTextResponse;
use PHPUnit\Framework\TestCase;

final class PlainTextResponseTest extends TestCase
{
    public function test_sets_the_plain_text_content_type_and_body(): void
    {
        $response = PlainTextResponse::create('Hello, World!');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('Hello, World!', (string) $response->getBody());
    }

    public function test_accepts_a_custom_status(): void
    {
        $response = PlainTextResponse::create('Gone', 410);

        self::assertSame(410, $response->getStatusCode());
    }

    public function test_accepts_custom_headers_but_keeps_its_content_type(): void
    {
        $response = PlainTextResponse::create(
            'Private',
            headers: ['Cache-Control' => 'no-store', 'content-type' => 'text/html'],
        );

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['text/plain; charset=utf-8'], $response->getHeader('Content-Type'));
    }

    public function test_a_caller_content_type_in_any_case_leaves_exactly_one_line(): void
    {
        $response = PlainTextResponse::create('x', headers: ['content-type' => 'x/y']);

        self::assertSame(['Content-Type' => ['text/plain; charset=utf-8']], $response->getHeaders());
    }

    public function test_the_body_reads_twice_and_takes_appended_bytes(): void
    {
        $body = PlainTextResponse::create('Hello')->getBody();

        self::assertSame('Hello', (string) $body);
        self::assertSame('Hello', (string) $body);

        $body->write(', World!');

        self::assertSame('Hello, World!', (string) $body);
    }
}
