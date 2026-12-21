<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use Kinetis\HttpServer\ChunkedBody;
use Kinetis\HttpServer\ParsedHead;
use Kinetis\HttpServer\RequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestParserTest extends TestCase
{
    private const int CEILING = 1_024;

    public function test_it_reads_an_origin_form_request(): void
    {
        $raw = "GET /users/7?sort=name HTTP/1.1\r\nHost: example.com:8080\r\nX-A: 1\r\nX-A: 2 \r\n\r\n";
        $parsed = RequestParser::parse($raw . 'GET', self::CEILING);

        self::assertIsArray($parsed);
        [$head, $body, $length] = $parsed;
        self::assertSame('GET', $head->method);
        self::assertSame('/users/7?sort=name', $head->requestTarget);
        self::assertSame('/users/7', $head->path);
        self::assertSame('sort=name', $head->query);
        self::assertSame('example.com:8080', $head->authority);
        self::assertSame('1.1', $head->protocolVersion);
        self::assertSame(['Host' => ['example.com:8080'], 'X-A' => ['1, 2']], $head->headers);
        self::assertSame(['host' => 'Host', 'x-a' => 'X-A'], $head->headerNames);
        self::assertTrue($head->keepAlive);
        self::assertSame('', $body);
        self::assertSame(\strlen($raw), $length);
    }

    /**
     * A repeated field folds into one value under the name the client
     * sent first, `Cookie` with `; `, every other field with `, `.
     */
    public function test_repeated_fields_fold_under_the_first_name_sent(): void
    {
        $head = RequestParser::head("GET / HTTP/1.1\r\nhost: a\r\nCookie: a=1\r\nX-A: 1\r\ncookie: b=2\r\nx-a:  2 \r\nX-Empty:\r\n\r\n");

        self::assertInstanceOf(ParsedHead::class, $head);
        self::assertSame(['host' => ['a'], 'Cookie' => ['a=1; b=2'], 'X-A' => ['1, 2'], 'X-Empty' => ['']], $head->headers);
        self::assertSame(['host' => 'host', 'cookie' => 'Cookie', 'x-a' => 'X-A', 'x-empty' => 'X-Empty'], $head->headerNames);
    }

    public function test_a_sized_and_a_chunked_body_are_read_whole(): void
    {
        $sized = RequestParser::parse("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 5\r\n\r\nhelloGET", self::CEILING);
        $chunked = RequestParser::parse("POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: Chunked\r\n\r\n5;ext=1\r\nhello\r\n3\r\n wo\r\n0\r\n\r\nGET", self::CEILING);

        self::assertIsArray($sized);
        self::assertSame('hello', $sized[1]);
        self::assertSame(\strlen("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 5\r\n\r\nhello"), $sized[2]);
        self::assertIsArray($chunked);
        self::assertSame('hello wo', $chunked[1]);
        self::assertSame(\strlen("POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: Chunked\r\n\r\n5;ext=1\r\nhello\r\n3\r\n wo\r\n0\r\n\r\n"), $chunked[2]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requests(): iterable
    {
        yield 'a plain request' => ["GET /a?b=c HTTP/1.1\r\nHost: example.com\r\nCookie: a=1\r\nCookie: b=2\r\n\r\n"];
        yield 'a sized body' => ["POST /echo HTTP/1.1\r\nHost: a\r\nContent-Length: 11\r\n\r\nhello world"];
        yield 'a chunked body' => ["POST /echo HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n6; x=y\r\n world\r\n0\r\n\r\n"];
        yield 'two pipelined requests' => ["GET /1 HTTP/1.1\r\nHost: a\r\n\r\nGET /2 HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'leading empty lines' => ["\r\n\r\nGET / HTTP/1.0\r\n\r\n"];
        yield 'an absolute-form target' => ["GET http://other.example:81/p HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a bare LF in a header' => ["GET / HTTP/1.1\r\nHost: a\nX: y\r\n\r\n"];
        yield 'a non-empty trailer' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-T: 1\r\n\r\n"];
        yield 'a chunk past the ceiling' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n400\r\n" . str_repeat('a', 1024) . "\r\n1\r\nb\r\n0\r\n\r\n"];
        yield 'a declared length past the ceiling' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 1025\r\n\r\nabc"];
        yield 'repeated fields in mixed case' => ["GET /p?q=1 HTTP/1.1\r\nHost: a\r\nCookie: a=1\r\ncookie: b=2\r\nX-A: 1\r\nx-a:2\r\nX-Empty:\r\nExpect: 100-continue\r\nConnection: keep-alive, Close\r\nX-Forwarded-Proto: https\r\n\r\n"];
        yield 'a missing chunk terminator' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nabX\r\n0\r\n\r\n"];
    }

    /**
     * However a request's bytes are split across reads, any answer the
     * parser gives on the bytes so far is the answer it gives on the
     * whole: a request is never answered differently, or early, because
     * of where a read ended.
     */
    #[DataProvider('requests')]
    public function test_a_request_split_at_every_offset_parses_as_the_whole_does(string $raw): void
    {
        $whole = RequestParser::parse($raw, self::CEILING);
        self::assertNotNull($whole, 'the whole request is complete');

        for ($offset = 0; $offset < \strlen($raw); $offset++) {
            $prefix = RequestParser::parse(substr($raw, 0, $offset), self::CEILING);

            if ($prefix !== null) {
                self::assertEquals($whole, $prefix, "the answer on the first {$offset} bytes");
            }

            $head = RequestParser::head(substr($raw, 0, $offset));

            if ($head !== null) {
                self::assertEquals(RequestParser::head($raw), $head, "the head on the first {$offset} bytes");
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousFraming(): iterable
    {
        yield 'Content-Length and Transfer-Encoding' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'two Content-Length values' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3\r\nContent-Length: 4\r\n\r\nabcd"];
        yield 'a Content-Length list that disagrees' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3, 4\r\n\r\nabcd"];
        yield 'a Content-Length that is no number' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: +3\r\n\r\nabc"];
        yield 'a coding other than chunked' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n"];
        yield 'chunked twice' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'chunked on HTTP/1.0' => ["POST / HTTP/1.0\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'an obs-fold' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A: one\r\n two\r\n\r\n"];
        yield 'a space before the colon' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A : one\r\n\r\n"];
        yield 'a NUL in a value' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A: o\x00ne\r\n\r\n"];
        yield 'a CR inside a value' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A: o\rne\r\n\r\n"];
        yield 'a name byte past ASCII' => ["GET / HTTP/1.1\r\nHost: a\r\nX-\xC3\xA9: one\r\n\r\n"];
        yield 'no Host on HTTP/1.1' => ["GET / HTTP/1.1\r\nX-A: one\r\n\r\n"];
        yield 'two Hosts' => ["GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n"];
        yield 'a Host no authority holds' => ["GET / HTTP/1.1\r\nHost: a/b\r\n\r\n"];
        yield 'a Host with userinfo' => ["GET / HTTP/1.1\r\nHost: u@a\r\n\r\n"];
        yield 'a non-empty trailer' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nX-T: 1\r\n\r\n"];
        yield 'a bare LF ending the request line' => ["GET / HTTP/1.1\nHost: a\r\n\r\n"];
        yield 'a bare LF ending the header section' => ["GET / HTTP/1.1\r\nHost: a\r\n\n"];
        yield 'a bare LF ending a chunk size' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n1\na\r\n0\r\n\r\n"];
        yield 'a chunk size that is not hex' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\nz\r\na\r\n0\r\n\r\n"];
        yield 'an unknown protocol version' => ["GET / HTTP/2.0\r\nHost: a\r\n\r\n"];
        yield 'two spaces in the request line' => ["GET  / HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a relative target' => ["GET users HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a bare LF before the request line' => ["\r\n\nGET / HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a bare LF ending a header line' => ["GET / HTTP/1.1\r\nHost: a\nX-A: one\r\n\r\n"];
        yield 'a bare CR ending a header line' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A: one\r\r\n\r\n"];
        yield 'a DEL in a value' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A: o\x7Fne\r\n\r\n"];
        yield 'an empty field name' => ["GET / HTTP/1.1\r\nHost: a\r\n: one\r\n\r\n"];
        yield 'a field line without a colon' => ["GET / HTTP/1.1\r\nHost: a\r\nX-A one\r\n\r\n"];
        yield 'a lowercase protocol name' => ["GET / http/1.1\r\nHost: a\r\n\r\n"];
        yield 'no target' => ["GET HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a control byte in the target' => ["GET /a\x01 HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a method that is not a token' => ["GE(T / HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'an empty Content-Length' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: \r\n\r\n"];
        yield 'an absolute-form target with userinfo' => ["GET http://u@a/ HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'an absolute-form target with a fragment' => ["GET http://a#f HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'an authority target on a method other than CONNECT' => ["GET example.com:443 HTTP/1.1\r\nHost: a\r\n\r\n"];
        yield 'a chunk line past 1 KiB' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n1;" . str_repeat('x', 1_100) . "\r\na\r\n0\r\n\r\n"];
    }

    /**
     * Within a header section the first line that fails decides the
     * answer, in the order the lines are sent.
     */
    public function test_the_first_failing_line_decides_between_400_and_431(): void
    {
        $fields = str_repeat("X-A: 1\r\n", 99);

        self::assertSame(431, RequestParser::parse("GET / HTTP/1.1\r\nHost: a\r\n{$fields}X-B : bad\r\n\r\n", self::CEILING), 'the 101st field, though malformed');
        self::assertSame(400, RequestParser::parse("GET / HTTP/1.1\r\nHost: a\r\nX-B : bad\r\n{$fields}X-C: 1\r\n\r\n", self::CEILING), 'a malformed line before the 101st');
        self::assertSame(400, RequestParser::parse("GET / HTTP/1.1\r\nHost: a\r\nX-B : bad\r\nX-Big: " . str_repeat('a', RequestParser::MAX_HEAD_BYTES) . "\r\n\r\n", self::CEILING), 'a malformed line before the section passes 32 KiB');
        self::assertSame(400, RequestParser::head(str_repeat("\r\n", RequestParser::MAX_HEAD_BYTES / 2 + 1) . "GET / HTTP/1.1\r\nHost: a\r\n\r\n"), 'empty lines past the section limit');
    }

    public function test_a_repeated_expect_is_read_from_its_last_field_and_a_repeated_host_from_neither(): void
    {
        $expecting = RequestParser::head("POST / HTTP/1.1\r\nHost: a\r\nExpect: foo\r\nExpect: 100-continue\r\nContent-Length: 3\r\n\r\n");
        $notExpecting = RequestParser::head("POST / HTTP/1.1\r\nHost: a\r\nExpect: 100-continue\r\nExpect: foo\r\nContent-Length: 3\r\n\r\n");

        self::assertInstanceOf(ParsedHead::class, $expecting);
        self::assertTrue($expecting->expectsContinue);
        self::assertInstanceOf(ParsedHead::class, $notExpecting);
        self::assertFalse($notExpecting->expectsContinue);
        self::assertSame(400, RequestParser::head("GET / HTTP/1.1\r\nhost: a\r\nHOST: a\r\n\r\n"), 'two Hosts in different case');
    }

    /**
     * Decoding a chunked body while its buffer grows reads each chunk
     * once: many tiny chunks arriving in 32 KiB appends cost a few times
     * one parse of the whole body, where decoding from the start on every
     * append costs about half as many times as there are appends.
     */
    public function test_a_chunked_body_decoded_as_its_buffer_grows_reads_each_chunk_once(): void
    {
        $data = str_repeat('a', 128 * 1024);
        $raw = "POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n"
            . implode('', array_map(static fn (string $byte): string => "1\r\n{$byte}\r\n", str_split($data)))
            . "0\r\n\r\n";
        $head = RequestParser::head($raw);
        self::assertInstanceOf(ParsedHead::class, $head);

        $started = hrtime(true);
        $once = RequestParser::body($head, $raw, \strlen($data));
        $whole = hrtime(true) - $started;

        $state = new ChunkedBody($head->length);
        $result = null;
        $started = hrtime(true);

        for ($offset = 32_768; $result === null; $offset += 32_768) {
            $result = RequestParser::body($head, substr($raw, 0, $offset), \strlen($data), $state);
        }

        $grown = hrtime(true) - $started;

        self::assertSame($once, $result);
        self::assertSame($data, $result[0] ?? null);
        self::assertLessThan(4 * $whole + 50_000_000, $grown, sprintf(
            'decoding as the buffer grew took %.0f ms, one whole parse %.0f ms',
            $grown / 1e6,
            $whole / 1e6,
        ));
    }

    #[DataProvider('ambiguousFraming')]
    public function test_ambiguous_framing_is_refused_with_400(string $raw): void
    {
        self::assertSame(400, RequestParser::parse($raw, self::CEILING));
    }

    public function test_a_request_line_past_8_kib_is_414(): void
    {
        $line = 'GET /' . str_repeat('a', RequestParser::MAX_REQUEST_LINE_BYTES) . ' HTTP/1.1';

        self::assertSame(414, RequestParser::parse($line, self::CEILING), 'before the line ends');
        self::assertSame(414, RequestParser::parse("{$line}\r\nHost: a\r\n\r\n", self::CEILING));
        self::assertIsArray(RequestParser::parse('GET /' . str_repeat('a', 8_170) . " HTTP/1.1\r\nHost: a\r\n\r\n", self::CEILING));
    }

    public function test_a_header_section_past_32_kib_or_100_fields_is_431(): void
    {
        $big = "GET / HTTP/1.1\r\nHost: a\r\nX-Big: " . str_repeat('a', RequestParser::MAX_HEAD_BYTES) . "\r\n\r\n";
        $many = "GET / HTTP/1.1\r\nHost: a\r\n" . str_repeat("X-A: 1\r\n", 100) . "\r\n";
        $hundred = "GET / HTTP/1.1\r\nHost: a\r\n" . str_repeat("X-A: 1\r\n", 99) . "\r\n";

        self::assertSame(431, RequestParser::parse($big, self::CEILING));
        self::assertSame(431, RequestParser::parse(substr($big, 0, RequestParser::MAX_HEAD_BYTES + 10), self::CEILING), 'before the section ends');
        self::assertSame(431, RequestParser::parse($many, self::CEILING));
        self::assertIsArray(RequestParser::parse($hundred, self::CEILING));
    }

    public function test_a_body_past_the_ceiling_is_413_before_it_is_read(): void
    {
        $head = "POST / HTTP/1.1\r\nHost: a\r\nContent-Length: " . (self::CEILING + 1) . "\r\n\r\n";

        self::assertSame(413, RequestParser::parse($head, self::CEILING), 'no body byte has arrived');
        self::assertSame(413, RequestParser::parse("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 99999999999999999999999\r\n\r\n", self::CEILING));
        self::assertIsArray(RequestParser::parse("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: " . self::CEILING . "\r\n\r\n" . str_repeat('a', self::CEILING), self::CEILING));

        $chunked = "POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n";
        self::assertSame(413, RequestParser::parse($chunked . "401\r\n", self::CEILING), 'the chunk that passes the ceiling, before its data');
        self::assertSame(413, RequestParser::parse($chunked . "400\r\n" . str_repeat('a', 1024) . "\r\n1\r\n", self::CEILING));
        self::assertIsArray(RequestParser::parse($chunked . "400\r\n" . str_repeat('a', 1024) . "\r\n0\r\n\r\n", self::CEILING));
    }

    public function test_an_absolute_form_authority_wins_over_host(): void
    {
        $head = RequestParser::head("GET HTTP://other.example:81?q=1 HTTP/1.1\r\nHost: a\r\n\r\n");

        self::assertInstanceOf(ParsedHead::class, $head);
        self::assertSame('other.example:81', $head->authority);
        self::assertSame('/', $head->path);
        self::assertSame('q=1', $head->query);
        self::assertSame('/?q=1', $head->requestTarget);
    }

    public function test_any_method_token_and_the_asterisk_and_connect_targets_are_read(): void
    {
        $search = RequestParser::head("M-SEARCH * HTTP/1.1\r\nHost: a\r\n\r\n");
        $connect = RequestParser::head("CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\n\r\n");

        self::assertInstanceOf(ParsedHead::class, $search);
        self::assertSame(['M-SEARCH', '*', ''], [$search->method, $search->requestTarget, $search->path]);
        self::assertInstanceOf(ParsedHead::class, $connect);
        self::assertSame(['example.com:443', '', 'example.com:443'], [$connect->requestTarget, $connect->path, $connect->authority]);
    }

    public function test_keep_alive_and_expect_continue_follow_the_version_and_headers(): void
    {
        $old = RequestParser::head("GET / HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
        $closing = RequestParser::head("GET / HTTP/1.1\r\nHost: a\r\nConnection: Upgrade, Close\r\n\r\n");
        $expecting = RequestParser::head("POST / HTTP/1.1\r\nHost: a\r\nExpect: 100-Continue\r\nContent-Length: 3\r\n\r\n");
        $sameLength = RequestParser::head("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 03\r\nContent-Length: 3, 3\r\n\r\n");

        self::assertInstanceOf(ParsedHead::class, $old);
        self::assertFalse($old->keepAlive, 'HTTP/1.0 always closes');
        self::assertNull($old->authority);
        self::assertInstanceOf(ParsedHead::class, $closing);
        self::assertFalse($closing->keepAlive);
        self::assertInstanceOf(ParsedHead::class, $expecting);
        self::assertTrue($expecting->expectsContinue);
        self::assertInstanceOf(ParsedHead::class, $sameLength);
        self::assertSame(3, $sameLength->contentLength);
    }
}
