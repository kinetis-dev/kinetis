<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Middleware;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Http\CallableRequestHandler;
use Kinetis\Http\Form\Exception\FormStagingException;
use Kinetis\Http\Form\FormLimits;
use Kinetis\Http\Kernel;
use Kinetis\Http\Middleware\RequestBodyMiddleware;
use Kinetis\Http\Routing\Router;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Kinetis\Tests\Http\Fixtures\BodylessReportingRequest;
use Kinetis\Tests\Http\Form\FailingStream;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * The one request-body contract every runtime delivers into: the byte
 * ceiling settled before the handler runs rather than while it reads,
 * and the form parse that follows it.
 *
 * What settling the ceiling first buys, and what a counting stream
 * wrapper cannot give, is that every way of reading the accepted body
 * returns the same bytes, the `(string)` cast included, which such a
 * wrapper has to answer with an empty string.
 */
final class RequestBodyMiddlewareTest extends TestCase
{
    private function middleware(int $maxBytes): RequestBodyMiddleware
    {
        return new RequestBodyMiddleware(new FormLimits($maxBytes));
    }

    private function handler(): CallableRequestHandler
    {
        return new CallableRequestHandler(static fn () => new Response(200));
    }

    public function test_a_non_positive_max_body_size_throws_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('MAX_BODY_SIZE must be a positive number of bytes');

        FormLimits::fromConfig(new Config(['MAX_BODY_SIZE' => '0']));
    }

    public function test_a_request_under_the_limit_passes_through(): void
    {
        $response = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Length' => '500'], body: str_repeat('x', 500)),
            $this->handler(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * A body exactly on the ceiling is accepted and one byte over is
     * not: the two cases a `>` and a `>=` disagree about, and the only
     * pair that pins which one this is.
     */
    public function test_the_ceiling_itself_is_accepted_and_one_byte_over_is_not(): void
    {
        $atLimit = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: str_repeat('x', 1_000)),
            $this->handler(),
        );
        $overLimit = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: str_repeat('x', 1_001)),
            $this->handler(),
        );

        self::assertSame(200, $atLimit->getStatusCode());
        self::assertSame(413, $overLimit->getStatusCode());
    }

    public function test_a_request_declaring_more_than_the_limit_is_rejected_with_413(): void
    {
        $response = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Length' => '1001']),
            $this->handler(),
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertArrayHasKey('error', json_decode((string) $response->getBody(), true));
    }

    public function test_the_handler_never_runs_once_the_limit_is_exceeded(): void
    {
        $calls = 0;
        $handler = new CallableRequestHandler(function () use (&$calls) {
            $calls++;

            return new Response(200);
        });

        $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: str_repeat('x', 2_000)),
            $handler,
        );

        self::assertSame(0, $calls);
    }

    /**
     * The declared-header check alone cannot catch either of these: a
     * missing `Content-Length` skips it, and a dishonest one passes it.
     * The staged byte count is what bounds both.
     */
    public function test_an_oversized_body_is_rejected_whatever_its_length_claimed(): void
    {
        $undeclared = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: str_repeat('x', 1_500)),
            $this->handler(),
        );
        $understated = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Length' => '10'], body: str_repeat('x', 1_500)),
            $this->handler(),
        );

        self::assertSame(413, $undeclared->getStatusCode());
        self::assertSame(413, $understated->getStatusCode());
    }

    /**
     * The failure a counting stream wrapper cannot prevent. `Stringable`
     * forbids `__toString()` from throwing, so a wrapper has to answer a
     * cast with an empty string once its cap is crossed, and a handler,
     * or any vendor middleware between the wrapper and it, reads that as
     * an absent optional body and carries on. Settling the ceiling in
     * front of the handler is what makes the case unreachable: the
     * request never arrives.
     */
    public function test_a_handler_that_only_casts_the_body_cannot_see_an_oversized_request_as_an_empty_one(): void
    {
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen = (string) $request->getBody();

            return new Response(200);
        });

        $response = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: str_repeat('x', 1_500)),
            $handler,
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertNull($seen, 'the handler must not have run at all');
    }

    /**
     * Every way of reading the accepted body agrees, and each one can be
     * used after the others; the staged stream is seekable, so nothing
     * downstream has to know whether something already read it.
     */
    public function test_read_get_contents_and_a_string_cast_all_return_the_identical_accepted_body(): void
    {
        $body = str_repeat('payload ', 100);
        $seen = [];
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $stream = $request->getBody();

            $seen['cast'] = (string) $stream;
            $stream->rewind();
            $seen['contents'] = $stream->getContents();
            $stream->rewind();

            $read = '';

            while (!$stream->eof()) {
                $read .= $stream->read(64);
            }

            $seen['read'] = $read;
            $seen['size'] = $stream->getSize();
            $seen['seekable'] = $stream->isSeekable();

            return new Response(200);
        });

        $response = $this->middleware(10_000)->process(new ServerRequest('POST', '/', body: $body), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($body, $seen['cast']);
        self::assertSame($body, $seen['contents']);
        self::assertSame($body, $seen['read']);
        self::assertSame(strlen($body), $seen['size']);
        self::assertTrue($seen['seekable']);
    }

    /**
     * A body that arrives on a pipe reports no size, cannot be rewound,
     * and can be read once, the ordinary shape of a real request body
     * under a SAPI. It has to stage exactly like any other.
     */
    public function test_a_non_seekable_incremental_body_is_staged_whole(): void
    {
        $body = str_repeat('chunk', 5_000);
        [$read, $write] = self::pipe();
        fwrite($write, $body);
        fclose($write);

        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen = (string) $request->getBody();

            return new Response(200);
        });

        $source = Stream::create($read);
        self::assertFalse($source->isSeekable(), 'a pipe is the case this test exists for');

        $response = $this->middleware(100_000)->process(
            new ServerRequest('POST', '/', body: $source),
            $handler,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($body, $seen);
    }

    public function test_a_non_seekable_body_past_the_ceiling_is_still_refused(): void
    {
        [$read, $write] = self::pipe();
        fwrite($write, str_repeat('x', 5_000));
        fclose($write);

        $response = $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', body: Stream::create($read)),
            $this->handler(),
        );

        self::assertSame(413, $response->getStatusCode());
    }

    /**
     * A temporary stream that stops accepting bytes is this worker's
     * failure, not the client's, so it is neither a `413` nor a `400`,
     * and the handle is closed on the way out rather than leaked.
     */
    public function test_a_staging_write_failure_is_an_infrastructure_failure_and_still_closes_the_handle(): void
    {
        FailingStream::register();
        FailingStream::reset();
        FailingStream::$chunkSize = 8;
        FailingStream::$refuseAfter = 32;

        try {
            $this->expectException(FormStagingException::class);

            \Kinetis\Http\Form\StagedRequestBody::stage(
                Stream::create(str_repeat('x', 1_000)),
                new FormLimits(10_000),
                null,
                FailingStream::open(...),
            );
        } finally {
            self::assertTrue(FailingStream::$closed, 'the staging handle is closed even when the write failed');
            FailingStream::reset();
            stream_wrapper_unregister(FailingStream::SCHEME);
        }
    }

    /**
     * The two things an empty read can mean, and the pair that keeps them
     * apart. A stream reports "not at the end" until a read has hit the
     * end, so an empty body's first read comes back empty from a stream
     * that then says it is done, and stages as the empty body it is. A
     * stream that comes back empty and still says there is more will
     * never yield anything, so it is refused rather than read forever.
     */
    public function test_an_empty_body_stages_whole_while_a_stream_that_stops_yielding_is_refused(): void
    {
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen = (string) $request->getBody();

            return new Response(200);
        });

        $response = $this->middleware(1_000)->process(new ServerRequest('POST', '/', body: ''), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $seen);

        FailingStream::register();
        FailingStream::reset();
        FailingStream::$stallReads = true;

        try {
            $this->expectException(FormStagingException::class);
            $this->expectExceptionMessage('stopped yielding bytes after 0 of them');

            \Kinetis\Http\Form\StagedRequestBody::stage(
                Stream::create(FailingStream::open()),
                new FormLimits(10_000),
                null,
            );
        } finally {
            FailingStream::reset();
            stream_wrapper_unregister(FailingStream::SCHEME);
        }
    }

    /**
     * A request without a body, the common GET, still reaches the handler
     * with a staged, seekable, rewound body, and staging it opens no
     * temporary stream: the first read already finds the end. A pipe is
     * what a bodiless request looks like when no header announces a body
     * and none arrives, and staging must not trust headers for that.
     */
    public function test_an_empty_body_opens_no_temporary_stream(): void
    {
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $body = $request->getBody();
            $seen = ['seekable' => $body->isSeekable(), 'tell' => $body->tell(), 'size' => $body->getSize(), 'contents' => (string) $body];

            return new Response(200);
        });

        $response = $this->middleware(1_000)->process(new ServerRequest('GET', '/'), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['seekable' => true, 'tell' => 0, 'size' => 0, 'contents' => ''], $seen);

        [$read, $write] = self::pipe();
        fclose($write);
        $opened = 0;

        foreach ([Stream::create(''), Stream::create($read)] as $body) {
            $staged = \Kinetis\Http\Form\StagedRequestBody::stage(
                $body,
                new FormLimits(1_000),
                null,
                static function () use (&$opened): mixed {
                    ++$opened;

                    return fopen('php://memory', 'r+');
                },
            );

            self::assertTrue($staged->isSeekable());
            self::assertSame(0, $staged->tell());
            self::assertSame('', (string) $staged);
        }

        self::assertSame(0, $opened, 'an empty body opened a temporary stream');
    }

    /**
     * A request that declares no body and whose stream is seekable and
     * sized 0 has nothing to stage: the handler receives the very stream
     * the adapter built, unread.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function bodylessHeaders(): iterable
    {
        yield 'no length' => [[]];
        yield 'a zero length' => [['Content-Length' => '0']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bodylessHeaders')]
    public function test_a_known_empty_body_reaches_the_handler_unstaged(array $headers): void
    {
        $body = Stream::create('');
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen = $request->getBody();

            return new Response(200);
        });

        $response = $this->middleware(1_000)->process(new ServerRequest('GET', '/', $headers, $body), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($body, $seen);
    }

    /**
     * An empty seekable body is staged all the same when a header
     * declares a body, and an empty body of unknown size is staged
     * whatever the headers say: the handler receives the staged stream,
     * not the adapter's.
     *
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function stagedEmptyBodies(): iterable
    {
        yield 'a transfer coding' => [['Transfer-Encoding' => 'chunked'], true];
        yield 'a non-zero length' => [['Content-Length' => '5'], true];
        yield 'an unknown size' => [[], false];
    }

    /**
     * @param array<string, string> $headers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stagedEmptyBodies')]
    public function test_an_empty_body_is_staged_when_a_header_or_its_size_leaves_it_unknown(array $headers, bool $seekable): void
    {
        [$read, $write] = self::pipe();
        fclose($write);
        $body = $seekable ? Stream::create('') : Stream::create($read);
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen) {
            $seen = $request->getBody();

            return new Response(200);
        });

        $response = $this->middleware(1_000)->process(new ServerRequest('POST', '/', $headers, $body), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(StreamInterface::class, $seen);
        self::assertNotSame($body, $seen);
        self::assertSame('', (string) $seen);
    }

    /**
     * A request reporting itself bodyless is handed on as it is, without
     * the middleware reading a header or its body.
     */
    public function test_a_request_reporting_itself_bodyless_is_handed_on_unread(): void
    {
        $request = new BodylessReportingRequest(true);
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $received) use (&$seen) {
            $seen = $received;

            return new Response(200);
        });

        $this->middleware(1_000)->process($request, $handler);

        self::assertSame($request, $seen);
        self::assertSame([], $request->reads);
    }

    /**
     * A request that implements the interface but answers false gets the
     * generic check, which stages a body a header declares.
     */
    public function test_a_request_not_reporting_itself_bodyless_gets_the_generic_check(): void
    {
        $request = new BodylessReportingRequest(false, ['Transfer-Encoding' => 'chunked']);
        $seen = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $received) use (&$seen) {
            $seen = $received->getBody();

            return new Response(200);
        });

        $this->middleware(1_000)->process($request, $handler);

        self::assertNotSame($request->getBody(), $seen);
        self::assertContains('hasHeader', $request->reads);
    }

    public function test_an_empty_form_is_still_parsed_to_an_empty_one(): void
    {
        $parsed = 'not called';
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$parsed) {
            $parsed = $request->getParsedBody();

            return new Response(200);
        });

        $this->middleware(1_000)->process(
            new ServerRequest('POST', '/', ['Content-Type' => 'application/x-www-form-urlencoded'], ''),
            $handler,
        );

        self::assertSame([], $parsed);
    }

    /**
     * The headers alone never decide: a server can drop a chunked
     * request's Transfer-Encoding, and an event can carry a body with no
     * length. A body with bytes in it, sized or not, is staged and bounded.
     */
    public function test_a_body_no_header_declares_is_still_bounded(): void
    {
        [$read, $write] = self::pipe();
        fwrite($write, str_repeat('x', 11));
        fclose($write);

        foreach ([Stream::create(str_repeat('x', 11)), Stream::create($read)] as $body) {
            $response = $this->middleware(10)->process(
                new ServerRequest('POST', '/', body: $body),
                $this->handler(),
            );

            self::assertSame(413, $response->getStatusCode());
        }
    }

    public function test_a_body_with_content_is_staged_through_the_temporary_stream(): void
    {
        $opened = 0;

        $staged = \Kinetis\Http\Form\StagedRequestBody::stage(
            Stream::create('a=1'),
            new FormLimits(1_000),
            3,
            static function () use (&$opened): mixed {
                ++$opened;

                return fopen('php://memory', 'r+');
            },
        );

        self::assertSame(1, $opened);
        self::assertSame(0, $staged->tell());
        self::assertSame('a=1', (string) $staged);
    }

    public function test_a_temporary_stream_that_cannot_be_opened_is_an_infrastructure_failure(): void
    {
        $this->expectException(FormStagingException::class);

        \Kinetis\Http\Form\StagedRequestBody::stage(
            Stream::create('body'),
            new FormLimits(10_000),
            null,
            static fn (): bool => false,
        );
    }

    /**
     * A body past 2 MiB, under a ceiling that admits it, stages whole
     * and in memory, so accepting a request of any size the operator
     * allows carries no dependency on temporary file storage.
     */
    public function test_a_body_past_two_mebibytes_stages_whole_in_memory(): void
    {
        $body = str_repeat('k', 3 * 1024 * 1024);

        $staged = \Kinetis\Http\Form\StagedRequestBody::stage(
            Stream::create($body),
            new FormLimits(4 * 1024 * 1024),
            null,
        );

        self::assertSame($body, (string) $staged);

        $resource = $staged->detach();
        self::assertIsResource($resource);
        self::assertSame('php://memory', stream_get_meta_data($resource)['uri']);
        fclose($resource);
    }

    public function test_defaults_to_two_mebibytes_when_unconfigured(): void
    {
        $middleware = new RequestBodyMiddleware(FormLimits::fromConfig(new Config([])));

        $underDefault = $middleware->process(
            new ServerRequest('POST', '/', headers: ['Content-Length' => (string) FormLimits::DEFAULT_MAX_BODY_BYTES]),
            $this->handler(),
        );
        $overDefault = $middleware->process(
            new ServerRequest('POST', '/', headers: ['Content-Length' => (string) (FormLimits::DEFAULT_MAX_BODY_BYTES + 1)]),
            $this->handler(),
        );

        self::assertSame(200, $underDefault->getStatusCode());
        self::assertSame(413, $overDefault->getStatusCode());
    }

    /**
     * A url-encoded body reaches the handler as `getParsedBody()`, and
     * the raw bytes are still there behind it, rewound.
     */
    public function test_a_url_encoded_body_is_parsed_and_left_readable(): void
    {
        $seen = null;
        $raw = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen, &$raw) {
            $seen = $request->getParsedBody();
            $raw = (string) $request->getBody();

            return new Response(200);
        });

        $response = $this->middleware(10_000)->process(
            new ServerRequest(
                'POST',
                '/',
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: 'name=Alon&tags%5B%5D=a&tags%5B%5D=b',
            ),
            $handler,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['name' => 'Alon', 'tags' => ['a', 'b']], $seen);
        self::assertSame('name=Alon&tags%5B%5D=a&tags%5B%5D=b', $raw);
    }

    /**
     * A multipart body reaches the handler as fields plus uploads, from
     * the same middleware every runtime's raw bytes arrive at.
     */
    public function test_a_multipart_body_becomes_fields_and_uploaded_files(): void
    {
        $body = "--B\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\nAlon\r\n"
            . "--B\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"a.png\"\r\n"
            . "Content-Type: image/png\r\n\r\npng bytes\r\n--B--\r\n";

        $parsed = null;
        $files = null;
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$parsed, &$files) {
            $parsed = $request->getParsedBody();
            $files = $request->getUploadedFiles();

            return new Response(200);
        });

        $response = $this->middleware(10_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Type' => 'multipart/form-data; boundary=B'], body: $body),
            $handler,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['name' => 'Alon'], $parsed);
        self::assertArrayHasKey('avatar', $files);
        self::assertSame('a.png', $files['avatar']->getClientFilename());
        self::assertSame('png bytes', (string) $files['avatar']->getStream());
    }

    /**
     * A multipart body the parser cannot read is the fixed `400` every
     * runtime answers with, never the parser's own text, which is
     * assembled from the input that failed.
     */
    public function test_an_unparseable_multipart_body_is_the_fixed_400(): void
    {
        $response = $this->middleware(10_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Type' => 'multipart/form-data'], body: 'not multipart'),
            $this->handler(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => RuntimeAdapterInterface::MALFORMED_BODY_MESSAGE],
            json_decode((string) $response->getBody(), true),
        );
    }

    /**
     * A form past a structural ceiling is a `413`, the same answer an
     * oversized one gets, and the handler never runs.
     */
    public function test_a_form_past_a_structural_ceiling_is_413(): void
    {
        $calls = 0;
        $handler = new CallableRequestHandler(function () use (&$calls) {
            $calls++;

            return new Response(200);
        });

        $pairs = [];

        for ($i = 0; $i <= FormLimits::MAX_INPUT_VARS; $i++) {
            $pairs[] = "f{$i}=1";
        }

        $response = $this->middleware(10_000_000)->process(
            new ServerRequest(
                'POST',
                '/',
                headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
                body: implode('&', $pairs),
            ),
            $handler,
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertSame(0, $calls);
    }

    /**
     * A body that is not a form is staged and handed on untouched, with no
     * parsed body invented for it, and every byte still there.
     */
    public function test_a_raw_body_is_staged_without_being_parsed(): void
    {
        $binary = random_bytes(2_048);
        $seen = null;
        $parsed = 'unset';
        $handler = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen, &$parsed) {
            $seen = (string) $request->getBody();
            $parsed = $request->getParsedBody();

            return new Response(200);
        });

        $response = $this->middleware(10_000)->process(
            new ServerRequest('POST', '/', headers: ['Content-Type' => 'application/octet-stream'], body: $binary),
            $handler,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($binary, $seen);
        self::assertNull($parsed);
    }

    public function test_runs_unconditionally_as_global_middleware_right_after_the_exception_handler(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config(['MAX_BODY_SIZE' => '1000']));
        $app->boot();

        $kernel = new Kernel($app, new Router());

        $response = $kernel->handle(new ServerRequest('POST', '/nonexistent', headers: ['Content-Length' => '1001']));

        // 413 rather than the 404 an unregistered route would otherwise
        // produce, proving this runs before routing, with no explicit
        // registration needed.
        self::assertSame(413, $response->getStatusCode());
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private static function pipe(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        self::assertIsArray($pair);

        return [$pair[0], $pair[1]];
    }
}
