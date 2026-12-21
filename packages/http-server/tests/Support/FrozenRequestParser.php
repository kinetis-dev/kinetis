<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests\Support;

/**
 * The reference for {@see \Kinetis\HttpServer\RequestParser::head()}: a
 * frozen copy of how it read a request line and header section, against
 * which the differential test compares the parser in src. It is never
 * edited; a change to the parser that changes any answer shows as a
 * difference from it. It holds only what head() reaches.
 */
final class FrozenRequestParser
{
    public const int MAX_REQUEST_LINE_BYTES = 8_192;

    public const int MAX_HEAD_BYTES = 32_768;

    public const int MAX_HEADER_FIELDS = 100;

    private const string REQUEST_LINE = "~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+) ([\\x21-\\x7E]+) HTTP/(1\\.[01])$~D";

    private const string FIELD_LINE = "~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+):[ \\t]*((?:[\\x21-\\x7E\\x80-\\xFF](?:[ \\t\\x21-\\x7E\\x80-\\xFF]*[\\x21-\\x7E\\x80-\\xFF])?)?)[ \\t]*$~D";

    /** Every field line of a header section, each with its CRLF, matched one after another from the start. */
    private const string FIELD_LINES = "~\\G([!#$%&'*+.^_`|\\~0-9A-Za-z-]+):[ \\t]*((?:[\\x21-\\x7E\\x80-\\xFF](?:[ \\t\\x21-\\x7E\\x80-\\xFF]*[\\x21-\\x7E\\x80-\\xFF])?)?)[ \\t]*\\r\\n~";

    /** A reg-name or an IP literal, with an optional port: what a URI authority without userinfo holds. */
    private const string AUTHORITY = "~^(?:\\[[0-9A-Fa-f:.]+\\]|[A-Za-z0-9._\\~!$&'()*+,;=%-]+)(?::[0-9]*)?$~D";

    private function __construct() {}

    /**
     * Reads the request line and header section at the start of $buffer.
     * Empty lines before the request line are skipped.
     */
    public static function head(string $buffer): FrozenParsedHead|int|null
    {
        $length = \strlen($buffer);
        $start = 0;

        while ($start + 1 < $length && $buffer[$start] === "\r" && $buffer[$start + 1] === "\n") {
            $start += 2;
        }

        if ($start > self::MAX_HEAD_BYTES) {
            return 400;
        }

        $end = strpos($buffer, "\r\n\r\n", $start);

        if ($end !== false && $end + 4 - $start <= self::MAX_HEAD_BYTES) {
            $head = self::wellFormed($buffer, $start, $end);

            if ($head !== null) {
                return $head;
            }
        }

        return self::lineByLine($buffer, $start, $length);
    }

    /**
     * The head that ends at $end, read with one match for the request
     * line and one for every field line, when each line is well formed
     * and within the limits: what settle() answers then is the answer.
     * Null for any other head, which lineByLine() reads to the status the
     * first failing line decides.
     */
    private static function wellFormed(string $buffer, int $start, int $end): FrozenParsedHead|int|null
    {
        $lineEnd = strpos($buffer, "\r\n", $start);

        if ($lineEnd === false
            || $lineEnd + 2 - $start > self::MAX_REQUEST_LINE_BYTES
            || preg_match(self::REQUEST_LINE, substr($buffer, $start, $lineEnd - $start), $line) !== 1) {
            return null;
        }

        $names = $values = [];

        if ($lineEnd < $end) {
            $block = substr($buffer, $lineEnd + 2, $end - $lineEnd);
            $count = preg_match_all(self::FIELD_LINES, $block, $fields);

            // Each match ends at the CRLF that ends its line and the
            // matches are contiguous from the block's start, so matching
            // as many lines as the block holds is matching all of them.
            if ($count === false || $count > self::MAX_HEADER_FIELDS || $count !== substr_count($block, "\r\n")) {
                return null;
            }

            [, $names, $values] = $fields;
        }

        return self::settle($line[1], $line[2], $line[3] === '1.1' ? '1.1' : '1.0', $names, $values, $end + 4);
    }

    /**
     * The head read one line at a time, for a buffer that does not hold a
     * well-formed head within the limits: null while a line is
     * incomplete and within its limit, else the status of the first line
     * that fails, or the head.
     */
    private static function lineByLine(string $buffer, int $start, int $length): FrozenParsedHead|int|null
    {
        $lineEnd = strpos($buffer, "\n", $start);

        if ($lineEnd === false) {
            return $length - $start > self::MAX_REQUEST_LINE_BYTES ? 414 : null;
        }

        if ($lineEnd + 1 - $start > self::MAX_REQUEST_LINE_BYTES) {
            return 414;
        }

        if ($lineEnd === $start || $buffer[$lineEnd - 1] !== "\r") {
            return 400;
        }

        if (preg_match(self::REQUEST_LINE, substr($buffer, $start, $lineEnd - 1 - $start), $line) !== 1) {
            return 400;
        }

        /** @var list<string> $names */
        $names = $values = [];
        $position = $lineEnd + 1;

        while (true) {
            $end = strpos($buffer, "\n", $position);

            if ($end === false) {
                return $length - $start > self::MAX_HEAD_BYTES ? 431 : null;
            }

            if ($end + 1 - $start > self::MAX_HEAD_BYTES) {
                return 431;
            }

            if ($end === $position || $buffer[$end - 1] !== "\r") {
                return 400;
            }

            if ($end - 1 === $position) {
                break;
            }

            if (\count($names) === self::MAX_HEADER_FIELDS) {
                return 431;
            }

            if (preg_match(self::FIELD_LINE, substr($buffer, $position, $end - 1 - $position), $field) !== 1) {
                return 400;
            }

            $names[] = $field[1];
            $values[] = $field[2];
            $position = $end + 1;
        }

        return self::settle($line[1], $line[2], $line[3] === '1.1' ? '1.1' : '1.0', $names, $values, $end + 1);
    }

    /**
     * Folds the fields into the headers a request answers with, one value
     * per name the way RFC 9110 §5.3 allows (`, ` for a repeated field,
     * `; ` for `Cookie`, RFC 6265 §5.4), under the case the client sent
     * first, and settles the framing from them.
     *
     * The framing reads a folded value as it would read each field: a
     * `Content-Length` or `Connection` list splits at the same commas, and
     * a repeated `Transfer-Encoding` folds to a value that is not exactly
     * `chunked`. A repeated `Host` and a repeated `Expect`, whose last
     * field is the one read, are noted while folding.
     *
     * @param '1.0'|'1.1' $version
     * @param list<string> $names
     * @param list<string> $values
     */
    private static function settle(string $method, string $target, string $version, array $names, array $values, int $length): FrozenParsedHead|int
    {
        $headers = $headerNames = [];
        $hostRepeated = false;
        $expect = null;

        foreach ($names as $i => $name) {
            $lower = strtolower($name);
            $stored = $headerNames[$lower] ?? null;

            if ($stored === null) {
                $headerNames[$lower] = $name;
                $headers[$name] = [$values[$i]];

                continue;
            }

            $headers[$stored][0] .= ($lower === 'cookie' ? '; ' : ', ') . $values[$i];

            if ($lower === 'host') {
                $hostRepeated = true;
            } elseif ($lower === 'expect') {
                $expect = $values[$i];
            }
        }

        $hostName = $headerNames['host'] ?? null;

        if ($hostRepeated || ($version === '1.1' && $hostName === null)) {
            return 400;
        }

        $host = $hostName === null ? '' : $headers[$hostName][0];

        if ($host !== '' && preg_match(self::AUTHORITY, $host) !== 1) {
            return 400;
        }

        $lengths = isset($headerNames['content-length']) ? $headers[$headerNames['content-length']][0] : null;
        $codings = isset($headerNames['transfer-encoding']) ? $headers[$headerNames['transfer-encoding']][0] : null;
        $expect ??= isset($headerNames['expect']) ? $headers[$headerNames['expect']][0] : null;

        $chunked = false;
        $contentLength = null;

        if ($codings !== null) {
            if ($lengths !== null || $version === '1.0' || strcasecmp($codings, 'chunked') !== 0) {
                return 400;
            }

            $chunked = true;
        } elseif ($lengths !== null) {
            $contentLength = self::contentLength($lengths);

            if ($contentLength === null) {
                return 400;
            }
        }

        $target = self::target($method, $target);

        if ($target === null) {
            return 400;
        }

        [$requestTarget, $path, $query, $authority] = $target;
        $keepAlive = $version === '1.1';

        if (isset($headerNames['connection'])) {
            foreach (explode(',', $headers[$headerNames['connection']][0]) as $option) {
                if (strcasecmp(trim($option), 'close') === 0) {
                    $keepAlive = false;
                }
            }
        }

        return new FrozenParsedHead(
            $method,
            $requestTarget,
            $path,
            $query,
            $authority ?? ($host === '' ? null : $host),
            $version,
            $headers,
            $headerNames,
            $length,
            $contentLength,
            $chunked,
            $keepAlive,
            $version === '1.1' && $expect !== null && strcasecmp($expect, '100-continue') === 0,
        );
    }

    /**
     * One length, however many fields or list members carried it; null
     * when one is not a number or two disagree. A length too long to be
     * an integer is past any ceiling.
     */
    private static function contentLength(string $value): ?int
    {
        $settled = null;

        foreach (explode(',', $value) as $member) {
            $member = trim($member, " \t");

            if ($member === '' || !ctype_digit($member)) {
                return null;
            }

            $member = ltrim($member, '0');
            $member = $member === '' ? '0' : $member;

            if ($settled !== null && $settled !== $member) {
                return null;
            }

            $settled = $member;
        }

        return \strlen($settled) > 18 ? \PHP_INT_MAX : (int) $settled;
    }

    /**
     * @return array{string, string, string, ?string}|null the request
     *     target, path, query and the authority the target names
     */
    private static function target(string $method, string $target): ?array
    {
        if ($target === '*') {
            return ['*', '', '', null];
        }

        if ($target[0] === '/') {
            return self::originForm($target, null);
        }

        if (preg_match('~^https?://([^/?#]*)(.*)$~iD', $target, $absolute) === 1) {
            if (preg_match(self::AUTHORITY, $absolute[1]) !== 1) {
                return null;
            }

            $rest = $absolute[2];

            if ($rest === '' || $rest[0] === '?') {
                $rest = '/' . $rest;
            } elseif ($rest[0] !== '/') {
                return null;
            }

            return self::originForm($rest, $absolute[1]);
        }

        if ($method === 'CONNECT' && preg_match(self::AUTHORITY, $target) === 1) {
            return [$target, '', '', $target];
        }

        return null;
    }

    /**
     * @return array{string, string, string, ?string}
     */
    private static function originForm(string $target, ?string $authority): array
    {
        $mark = strpos($target, '?');

        return $mark === false
            ? [$target, $target, '', $authority]
            : [$target, substr($target, 0, $mark), substr($target, $mark + 1), $authority];
    }
}
