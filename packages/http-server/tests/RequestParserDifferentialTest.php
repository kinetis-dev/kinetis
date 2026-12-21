<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use Kinetis\HttpServer\ParsedHead;
use Kinetis\HttpServer\RequestParser;
use Kinetis\HttpServer\Tests\Support\FrozenParsedHead;
use Kinetis\HttpServer\Tests\Support\FrozenRequestParser;
use PHPUnit\Framework\TestCase;

/**
 * The parser against its frozen reference: for every input of a fixed
 * corpus, and for prefixes of each, {@see RequestParser::head()} answers
 * exactly as {@see FrozenRequestParser::head()} does: the same null, the
 * same status, or a head with every field the same.
 */
final class RequestParserDifferentialTest extends TestCase
{
    /** Random inputs of each kind; the seed fixes them. */
    private const int RANDOM_INPUTS = 1_500;

    private const int SEED = 9_112;

    /** Inputs up to this length are compared at every prefix. */
    private const int EVERY_PREFIX_BELOW = 256;

    public function test_every_input_and_prefix_is_answered_as_the_frozen_parser_answers(): void
    {
        $differences = [];
        $heads = 0;

        foreach (self::corpus() as $raw) {
            $length = \strlen($raw);
            $cuts = $length < self::EVERY_PREFIX_BELOW ? range(0, $length) : [$length, $length - 1, intdiv($length, 2)];

            foreach ($cuts as $cut) {
                $part = substr($raw, 0, $cut);
                $expected = self::view(FrozenRequestParser::head($part));
                $actual = self::view(RequestParser::head($part));

                if (\is_array($expected)) {
                    $heads++;
                }

                if ($expected !== $actual && \count($differences) < 3) {
                    $differences[] = json_encode($part) . "\nexpected " . var_export($expected, true) . "\nactual " . var_export($actual, true);
                }
            }
        }

        self::assertSame([], $differences, implode("\n\n", $differences));
        self::assertGreaterThan(1_000, $heads, 'the corpus reaches the fold and the framing rules, not only refusals');
    }

    /**
     * A head as a comparable array, every field included, its headers in
     * the frozen shape: one list per name. Null and a status as they are.
     *
     * @return array<string, mixed>|int|null
     */
    private static function view(FrozenParsedHead|ParsedHead|int|null $head): array|int|null
    {
        if ($head instanceof FrozenParsedHead) {
            return get_object_vars($head);
        }

        if ($head instanceof ParsedHead) {
            $fields = get_object_vars($head);
            $fields['headers'] = array_map(static fn (string $value): array => [$value], $head->headers);

            return $fields;
        }

        return $head;
    }

    /**
     * @return list<string>
     */
    private static function corpus(): array
    {
        $inputs = [];

        foreach ([...RequestParserTest::requests(), ...RequestParserTest::ambiguousFraming()] as [$raw]) {
            $inputs[] = $raw;
        }

        foreach ([-2, -1, 0, 1] as $delta) {
            $line = 'GET /' . str_repeat('a', FrozenRequestParser::MAX_REQUEST_LINE_BYTES - 16 + $delta) . ' HTTP/1.1';
            $inputs[] = "{$line}\r\nHost: a\r\n\r\n";
            $inputs[] = $line;
        }

        $prefix = "GET / HTTP/1.1\r\nHost: a\r\nX-Big: ";

        foreach ([-4, -1, 0, 1, 4] as $delta) {
            $inputs[] = $prefix . str_repeat('a', FrozenRequestParser::MAX_HEAD_BYTES + $delta - \strlen($prefix) - 4) . "\r\n\r\n";
        }

        foreach ([-2, -1, 0, 1] as $delta) {
            $fields = FrozenRequestParser::MAX_HEADER_FIELDS + $delta;
            $inputs[] = "GET / HTTP/1.1\r\n" . str_repeat("X-A: 1\r\n", $fields - 1) . "Host: a\r\n\r\n";
            $inputs[] = "GET / HTTP/1.1\r\nHost: a\r\n" . str_repeat("x-a: 1\r\n", $fields) . "\r\n";
        }

        foreach ([-1, 0, 1] as $delta) {
            $inputs[] = str_repeat("\r\n", FrozenRequestParser::MAX_HEAD_BYTES / 2 + $delta) . "GET / HTTP/1.1\r\nHost: a\r\n\r\n";
        }

        mt_srand(self::SEED);

        for ($n = 0; $n < self::RANDOM_INPUTS; $n++) {
            $inputs[] = self::hostile();
            $inputs[] = self::wellFormed();
        }

        return $inputs;
    }

    /** A request whose every part may break a rule. */
    private static function hostile(): string
    {
        $raw = str_repeat("\r\n", mt_rand(0, 3) === 0 ? mt_rand(1, 2) : 0) . (mt_rand(0, 30) === 0 ? "\n" : '');
        $raw .= self::pick(['GET', 'POST', 'M-SEARCH', 'CONNECT', 'GE(T', '', 'get', 'OPTIONS'])
            . (mt_rand(0, 20) === 0 ? '  ' : ' ')
            . self::pick(['/', '/a?b=c', '/p?', '?x', '*', 'http://h:1/p', 'HTTP://h?q', 'https://[::1]:8/x', 'http://h', 'http:///x', 'http://u@h/', 'http://h#f', 'example.com:443', '[::1]:443', 'a', "/a\x01", '/a b', "/\x80"])
            . ' ' . self::pick(['HTTP/1.1', 'HTTP/1.0', 'HTTP/2.0', 'http/1.1', 'HTTP/1.1 ', 'HTTP/1.'])
            . self::lineEnd();

        for ($i = mt_rand(0, 12); $i > 0; $i--) {
            $name = self::pick(['Host', 'host', 'HOST', 'Content-Length', 'content-length', 'Transfer-Encoding', 'transfer-encoding', 'Expect', 'expect', 'Connection', 'Cookie', 'cookie', 'X-A', 'x-a', '123', '0', 'X-Forwarded-Proto', 'Accept', "X-\xC3\xA9", 'X A', '']);
            $value = strcasecmp($name, 'host') === 0 && mt_rand(0, 1) === 1
                ? self::pick(['a', 'a:80', '[::1]:8080', '[::1', 'u@a', 'a/b', ':80', '', 'a:', 'a:8x', 'A.B-c_~%20', 'a b', "a\x80"])
                : self::pick(['1', '3', '03', '3, 3', '3,4', '+3', '', ' ', "\t", 'chunked', 'Chunked', 'gzip, chunked', '100-continue', '100-Continue', 'foo', 'close', 'keep-alive, Close', 'a=1', 'b=2', ' lead', "trail \t", "in\tner sp", "\x80\xFF", "nul\x00", "del\x7F", "cr\rx", "lf\nx", str_repeat('v', 200)]);
            $raw .= (mt_rand(0, 40) === 0 ? ' ' : '') . $name . self::pick([': ', ':', ':  ', ":\t", ' : ', '']) . $value . self::lineEnd();
        }

        return $raw . (mt_rand(0, 15) === 0 ? self::pick(["\n", "\r", '', "\r\n\r\n"]) : "\r\n");
    }

    /** A request that mostly keeps the rules, so that folding and framing are reached. */
    private static function wellFormed(): string
    {
        $raw = (mt_rand(0, 5) === 0 ? "\r\n" : '')
            . self::pick(['GET', 'POST', 'M-SEARCH', 'CONNECT', 'PUT']) . ' '
            . self::pick(['/', '/a?b=c', '/p?', '*', 'http://h:1/p', 'HTTP://h?q', 'https://[::1]:8/x', 'http://h', 'example.com:443', '/x/y.z']) . ' '
            . (mt_rand(0, 4) === 0 ? 'HTTP/1.0' : 'HTTP/1.1') . "\r\n";

        if (mt_rand(0, 6) !== 0) {
            $raw .= self::pick(['Host', 'host']) . ': ' . self::pick(['a', 'a:80', '[::1]:8080', 'A.B-c_~%20', 'a:', 'h.example']) . "\r\n";
        }

        for ($i = mt_rand(0, 6); $i > 0; $i--) {
            $name = self::pick(['Content-Length', 'content-length', 'Transfer-Encoding', 'Expect', 'expect', 'Connection', 'connection', 'Cookie', 'cookie', 'X-A', 'x-a', 'X-a', '123', '0', 'X-Forwarded-Proto', 'Accept', 'User-Agent', 'Host']);
            $value = self::pick(['1', '3', '03', '3, 3', '3,4', '0', '', 'chunked', 'Chunked', 'gzip, chunked', '100-continue', '100-Continue', 'foo', 'close', 'keep-alive, Close', 'Upgrade', 'a=1', 'b=2', "in\tner sp", "\x80\xFF", 'https', 'http', "trail \t", ' lead']);
            $raw .= $name . self::pick([': ', ':', ":\t", ':  ']) . $value . "\r\n";
        }

        return $raw . "\r\n" . (mt_rand(0, 2) === 0 ? 'abc' : '');
    }

    private static function lineEnd(): string
    {
        return self::pick(["\r\n", "\r\n", "\r\n", "\r\n", "\n", "\r", "\r\r\n"]);
    }

    /**
     * @param non-empty-list<string> $choices
     */
    private static function pick(array $choices): string
    {
        return $choices[mt_rand(0, \count($choices) - 1)];
    }
}
