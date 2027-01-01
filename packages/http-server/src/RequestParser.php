<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

/**
 * HTTP/1.1 request framing (RFC 9112) as pure functions over the bytes a
 * connection has buffered. Each answers null while it needs more bytes,
 * the status to refuse the request with, or what it read. A decision is
 * taken only on a complete line, and a length limit is applied to an
 * incomplete line the way it is to the complete one, so the answer for
 * a request does not depend on how its bytes were split across reads.
 *
 * Anything whose framing two parsers could read differently is refused
 * with `400`, and the connection closes after it: `Content-Length` with
 * `Transfer-Encoding`, `Content-Length` values that differ, a
 * `Transfer-Encoding` other than exactly `chunked`, a folded header line,
 * whitespace before a field's colon, a byte no field may hold, a line
 * ended by a bare LF, a missing or repeated `Host` on HTTP/1.1, and a
 * trailer section that is not empty. A request line past
 * {@see MAX_REQUEST_LINE_BYTES} is `414`; a header section past
 * {@see MAX_HEAD_BYTES} or {@see MAX_HEADER_FIELDS} fields is `431`; a
 * body past the ceiling is `413`, a declared one before any of it is
 * read and a chunked one at the chunk that passes it.
 *
 * Any method token is accepted. The target may be origin-form, `*`,
 * absolute-form (whose authority wins over `Host`), or a `CONNECT`
 * authority.
 *
 * @internal
 */
final class RequestParser
{
    public const int MAX_REQUEST_LINE_BYTES = 8_192;

    public const int MAX_HEAD_BYTES = 32_768;

    public const int MAX_HEADER_FIELDS = 100;

    private const int MAX_CHUNK_LINE_BYTES = 1_024;

    private const string REQUEST_LINE = "~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+) ([\\x21-\\x7E]+) HTTP/(1\\.[01])$~D";

    private const string FIELD_LINE = "~^([!#$%&'*+.^_`|\\~0-9A-Za-z-]+):[ \\t]*((?:[\\x21-\\x7E\\x80-\\xFF](?:[ \\t\\x21-\\x7E\\x80-\\xFF]*[\\x21-\\x7E\\x80-\\xFF])?)?)[ \\t]*$~D";

    /** Every field line of a header section, each with its CRLF, matched one after another from the start. */
    private const string FIELD_LINES = "~\\G([!#$%&'*+.^_`|\\~0-9A-Za-z-]+):[ \\t]*((?:[\\x21-\\x7E\\x80-\\xFF](?:[ \\t\\x21-\\x7E\\x80-\\xFF]*[\\x21-\\x7E\\x80-\\xFF])?)?)[ \\t]*\\r\\n~";

    /** A reg-name or an IP literal, with an optional port: what a URI authority without userinfo holds. */
    private const string AUTHORITY = "~^(?:\\[[0-9A-Fa-f:.]+\\]|[A-Za-z0-9._\\~!$&'()*+,;=%-]+)(?::[0-9]*)?$~D";

    private const string CHUNK_LINE = "~^([0-9A-Fa-f]+)(?:[ \\t]*;[ \\t\\x21-\\x7E\\x80-\\xFF]*)?$~D";

    private function __construct() {}

    /**
     * Reads the request line and header section at the start of $buffer.
     * Empty lines before the request line are skipped.
     */
    public static function head(string $buffer): ParsedHead|int|null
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
    private static function wellFormed(string $buffer, int $start, int $end): ParsedHead|int|null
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
    private static function lineByLine(string $buffer, int $start, int $length): ParsedHead|int|null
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
     * Reads the body that follows $head in $buffer, at most
     * $maxBodyBytes of it.
     *
     * A chunked body is decoded from where $chunked says the last call
     * stopped, so a caller that passes the same state while its buffer
     * grows has each chunk read once. Without one, decoding starts at the
     * body's first byte.
     *
     * @return array{string, int}|int|null the body and the bytes from the
     *     head's end to the body's end in $buffer, a status, or null while
     *     it is incomplete
     */
    public static function body(ParsedHead $head, string $buffer, int $maxBodyBytes, ?ChunkedBody $chunked = null): array|int|null
    {
        if (!$head->chunked) {
            $declared = $head->contentLength ?? 0;

            if ($declared > $maxBodyBytes) {
                return 413;
            }

            if (\strlen($buffer) - $head->length < $declared) {
                return null;
            }

            return [$declared === 0 ? '' : substr($buffer, $head->length, $declared), $declared];
        }

        $state = $chunked ?? new ChunkedBody($head->length);
        $length = \strlen($buffer);

        while (true) {
            $position = $state->position;
            $lineEnd = strpos($buffer, "\n", $position);

            if ($lineEnd === false) {
                return $length - $position > self::MAX_CHUNK_LINE_BYTES ? 400 : null;
            }

            if ($lineEnd + 1 - $position > self::MAX_CHUNK_LINE_BYTES
                || $lineEnd === $position
                || $buffer[$lineEnd - 1] !== "\r"
                || preg_match(self::CHUNK_LINE, substr($buffer, $position, $lineEnd - 1 - $position), $chunk) !== 1) {
                return 400;
            }

            $digits = ltrim($chunk[1], '0');
            $hex = $digits === '' ? '0' : $digits;
            $size = \strlen($digits) > 15 ? \PHP_INT_MAX : (int) hexdec($hex);
            $dataStart = $lineEnd + 1;

            if ($size === 0) {
                // The last chunk: only the empty line that closes an empty
                // trailer section may follow. Left at this chunk's line
                // until that line is in, which is constant work per call.
                if ($length < $dataStart + 2) {
                    return $length > $dataStart && $buffer[$dataStart] !== "\r" ? 400 : null;
                }

                return $buffer[$dataStart] === "\r" && $buffer[$dataStart + 1] === "\n"
                    ? [$state->decoded, $dataStart + 2 - $head->length]
                    : 400;
            }

            if ($size > $maxBodyBytes - \strlen($state->decoded)) {
                return 413;
            }

            $dataEnd = $dataStart + $size;

            if ($length < $dataEnd + 2) {
                return $length > $dataEnd && $buffer[$dataEnd] !== "\r" ? 400 : null;
            }

            if ($buffer[$dataEnd] !== "\r" || $buffer[$dataEnd + 1] !== "\n") {
                return 400;
            }

            $state->decoded .= substr($buffer, $dataStart, $size);
            $state->position = $dataEnd + 2;
        }
    }

    /**
     * The whole request at the start of $buffer, for a caller that has
     * nothing to do between the head and the body.
     *
     * @return array{ParsedHead, string, int}|int|null the head, the body
     *     and the bytes the request took, a status, or null
     */
    public static function parse(string $buffer, int $maxBodyBytes): array|int|null
    {
        $head = self::head($buffer);

        if (!$head instanceof ParsedHead) {
            return $head;
        }

        $body = self::body($head, $buffer, $maxBodyBytes);

        if (!\is_array($body)) {
            return $body;
        }

        return [$head, $body[0], $head->length + $body[1]];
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
    private static function settle(string $method, string $target, string $version, array $names, array $values, int $length): ParsedHead|int
    {
        $headers = $headerNames = [];
        $hostRepeated = false;
        $expect = null;

        foreach ($names as $i => $name) {
            // @phpstan-ignore offsetAccess.notFound (the head parser gives a value for each name)
            $value = $values[$i];
            $lower = strtolower($name);
            $stored = $headerNames[$lower] ?? null;

            if ($stored === null) {
                $headerNames[$lower] = $name;
                $headers[$name] = [$value];

                continue;
            }

            // @phpstan-ignore offsetAccess.notFound ($headerNames holds the names $headers is keyed by)
            $headers[$stored][0] .= ($lower === 'cookie' ? '; ' : ', ') . $value;

            if ($lower === 'host') {
                $hostRepeated = true;
            } elseif ($lower === 'expect') {
                $expect = $value;
            }
        }

        $hostName = $headerNames['host'] ?? null;

        if ($hostRepeated || ($version === '1.1' && $hostName === null)) {
            return 400;
        }

        $host = $hostName === null ? '' : $headers[$hostName][0] ?? '';

        if ($host !== '' && preg_match(self::AUTHORITY, $host) !== 1) {
            return 400;
        }

        $lengths = isset($headerNames['content-length']) ? $headers[$headerNames['content-length']][0] ?? null : null;
        $codings = isset($headerNames['transfer-encoding']) ? $headers[$headerNames['transfer-encoding']][0] ?? null : null;
        $expect ??= isset($headerNames['expect']) ? $headers[$headerNames['expect']][0] ?? null : null;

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
            foreach (explode(',', $headers[$headerNames['connection']][0] ?? '') as $option) {
                if (strcasecmp(trim($option), 'close') === 0) {
                    $keepAlive = false;
                }
            }
        }

        return new ParsedHead(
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
