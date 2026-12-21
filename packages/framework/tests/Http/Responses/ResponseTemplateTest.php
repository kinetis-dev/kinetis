<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Responses;

use Closure;
use Kinetis\Http\Responses\BufferedResponse;
use Kinetis\Http\Responses\JsonResponse;
use Kinetis\Http\Responses\PlainTextResponse;
use Kinetis\Http\StringStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * A plain-text or JSON response built with the default status and no
 * caller header is cloned from a template its factory keeps. It must be
 * the response the factory builds without one, and nothing done to it
 * may reach the template or the next response.
 */
final class ResponseTemplateTest extends TestCase
{
    /**
     * Each factory beside the response it builds without a template, from
     * the same prepared header.
     *
     * @return iterable<string, array{Closure(string): ResponseInterface, Closure(string): BufferedResponse, string}>
     */
    public static function factories(): iterable
    {
        yield 'plain text' => [
            static fn (string $body): ResponseInterface => PlainTextResponse::create($body),
            static fn (string $body): BufferedResponse => BufferedResponse::withPreparedHeader(
                200,
                [],
                $body,
                ['Content-Type', 'content-type', ['text/plain; charset=utf-8'], "Content-Type: text/plain; charset=utf-8\r\n"],
            ),
            'hello',
        ];
        yield 'json' => [
            static fn (string $body): ResponseInterface => JsonResponse::create(json_decode($body, true)),
            static fn (string $body): BufferedResponse => BufferedResponse::withPreparedHeader(
                200,
                [],
                $body,
                ['Content-Type', 'content-type', ['application/json'], "Content-Type: application/json\r\n"],
            ),
            '{"a":"b"}',
        ];
    }

    /**
     * @param Closure(string): ResponseInterface $factory
     * @param Closure(string): BufferedResponse $direct
     */
    #[DataProvider('factories')]
    public function test_a_default_call_builds_what_the_direct_path_builds(Closure $factory, Closure $direct, string $body): void
    {
        $expected = $direct($body);
        $response = $factory($body);

        self::assertInstanceOf(BufferedResponse::class, $response);
        self::assertEquals($expected, $response);
        self::assertSame(self::view($expected), self::view($response));
        self::assertSame(
            "HTTP/1.1 200 OK\r\n" . $expected->headerLines() . "\r\n" . $body,
            self::wire($response),
        );
    }

    /**
     * @param Closure(string): ResponseInterface $factory
     * @param Closure(string): BufferedResponse $direct
     */
    #[DataProvider('factories')]
    public function test_editing_a_response_leaves_the_next_one_unaffected(Closure $factory, Closure $direct, string $body): void
    {
        $first = $factory($body);
        self::assertInstanceOf(BufferedResponse::class, $first);

        $stream = $first->getBody();
        $stream->seek(0, SEEK_END);
        $stream->write('-appended');
        $first->withHeader('X-Edited', '1');
        $first->withAddedHeader('Content-Type', 'text/csv');
        $first->withoutHeader('Content-Type');
        $first->withStatus(404);
        $first->withProtocolVersion('1.0');
        $first->withBody(new StringStream('replaced'));
        $first->withDefaultHeaders(['x-default' => ['X-Default', 'on', "X-Default: on\r\n"]]);
        self::assertSame($body . '-appended', $first->contents());

        $next = $factory($body);

        self::assertNotSame($first, $next);
        self::assertEquals($direct($body), $next);
        self::assertSame(self::view($direct($body)), self::view($next));
    }

    /**
     * @param Closure(string): ResponseInterface $factory
     */
    #[DataProvider('factories')]
    public function test_each_call_returns_its_own_body_and_stream(Closure $factory, Closure $direct, string $body): void
    {
        $first = $factory($body);
        $second = $factory($body);

        self::assertNotSame($first, $second);
        self::assertNotSame($first->getBody(), $second->getBody());
    }

    /**
     * @return list<mixed>
     */
    private static function view(ResponseInterface $response): array
    {
        self::assertInstanceOf(BufferedResponse::class, $response);

        return [
            $response->getProtocolVersion(),
            $response->getStatusCode(),
            $response->getReasonPhrase(),
            $response->getHeaders(),
            $response->getHeader('content-type'),
            $response->getHeaderLine('CONTENT-TYPE'),
            $response->hasHeader('Content-Type'),
            $response->carries('content-type'),
            $response->headerLines(),
            $response->headerLines(['content-type' => true]),
            $response->contents(),
            (string) $response->getBody(),
        ];
    }

    /**
     * The head as a server writes it from the response's own lines, then
     * the body.
     */
    private static function wire(BufferedResponse $response): string
    {
        return "HTTP/{$response->getProtocolVersion()} {$response->getStatusCode()} {$response->getReasonPhrase()}\r\n"
            . $response->headerLines()
            . "\r\n"
            . $response->contents();
    }
}
