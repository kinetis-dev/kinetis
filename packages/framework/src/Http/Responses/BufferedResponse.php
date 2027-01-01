<?php

declare(strict_types=1);

namespace Kinetis\Http\Responses;

use InvalidArgumentException;
use Kinetis\Http\StringStream;
use Nyholm\Psr7\Response;
use Psr\Http\Message\StreamInterface;

/**
 * The buffered response the factories in this namespace build. Beside
 * each header it keeps the header's lines as they go on the wire
 * (`Name: value` and CRLF, one line per value), rendered when the header
 * is set, so a server writing its head concatenates them instead of
 * walking the headers again. Headers, status and reason phrase are
 * validated and ordered as Nyholm's response validates and orders them:
 * the head written for one equals the head written for a Nyholm response
 * built by the same calls.
 *
 * `withDefaultHeaders()` keeps the default headers it is given, those the
 * response lacks, as the caller's block rather than copying each into
 * the header tables: every accessor and the wire lines answer as if each
 * had been set after the response's own headers, in the block's order,
 * and the first call that edits the headers or lists them all folds the
 * block into the tables. The block a caller hands over is read, never
 * written.
 *
 * @internal
 */
final class BufferedResponse implements \Psr\Http\Message\ResponseInterface
{
    private const string NAME = "@^[!#$%&'*+.^_`|~0-9A-Za-z-]+$@D";

    private const string VALUE = "@^[ \t\x21-\x7E\x80-\xFF]*$@D";

    /** @var array<int, string> each status's default reason phrase, Nyholm's */
    private static array $phrases = [];

    /** @var array<string, list<string>> */
    private array $headers = [];

    /** @var array<string, string> lower-case name => name as stored */
    private array $names = [];

    /** @var array<string, string> lower-case name => its lines on the wire */
    private array $lines = [];

    /**
     * Default headers this response carries but has not folded into the
     * tables above, none of them among `$names`.
     *
     * @var array<string, array{string, string, string}> lower-case name => [name, value, line]
     */
    private array $defaults = [];

    private ?StreamInterface $stream = null;

    private string $reason;

    private string $protocol = '1.1';

    /**
     * @param array<string, string|int|float|list<string|int|float>> $headers
     */
    public function __construct(
        private int $status = 200,
        array $headers = [],
        private string $body = '',
    ) {
        // The cache holds only statuses defaultPhrase() accepts.
        $this->reason = self::$phrases[$status] ?? self::defaultPhrase($status);

        foreach ($headers as $name => $value) {
            $this->add((string) $name, $value);
        }
    }

    /**
     * A response built by the constructor, with every header in $headers
     * validated, and one prepared header added after them without
     * validating it again. $prepared is a class constant in framework
     * source holding the header as the constructor stores it: the name,
     * its lower-case form, the values and the wire lines; never a value
     * built from a request or a caller's argument. Its name must not be
     * among $headers.
     *
     * @internal for the factories in this namespace
     *
     * @param array<string, string> $headers
     * @param array{string, string, list<string>, string} $prepared
     */
    public static function withPreparedHeader(int $status, array $headers, string $body, array $prepared): self
    {
        $response = new self($status, $headers, $body);
        [$name, $lower, $values, $lines] = $prepared;
        $response->names[$lower] = $name;
        $response->headers[$name] = $values;
        $response->lines[$lower] = $lines;

        return $response;
    }

    /**
     * A clone of this response carrying $body, and no stream: how a
     * factory turns the template it keeps into the response it returns.
     * The template itself is never handed out, so nothing reads its
     * body or builds a stream on it.
     *
     * @internal for the factories in this namespace
     */
    public function withContents(string $body): self
    {
        $new = clone $this;
        $new->body = $body;
        $new->stream = null;

        return $new;
    }

    /**
     * The wire lines of every header, in the order getHeaders() lists
     * them, but those whose lower-case name is a key of $omit: the
     * headers a server writes itself.
     *
     * @param array<string, mixed> $omit
     */
    public function headerLines(array $omit = []): string
    {
        $lines = $this->lines;

        foreach ($omit as $lower => $_) {
            if (isset($lines[$lower])) {
                $lines = array_diff_key($lines, $omit);

                break;
            }
        }

        $wire = implode('', $lines);

        foreach ($this->defaults as $lower => [, , $line]) {
            if (!isset($omit[$lower])) {
                $wire .= $line;
            }
        }

        return $wire;
    }

    /**
     * An instance carrying every header in $headers that this response
     * does not already carry, compared case-insensitively, each under the
     * name and with the single value given; a header it already carries
     * keeps its own name and values. Returns this instance when it
     * carries them all. Keeps $headers as they are when the response
     * lacks all of them, so the caller's block is shared rather than
     * copied.
     *
     * The caller validated every name as a field name and every value as
     * a field value, so they are not validated again.
     *
     * @internal for {@see \Kinetis\Http\Middleware\SecurityHeadersMiddleware}
     *
     * @param array<string, array{string, string, string}> $headers keyed by lowercase name, each a [name, value, line] triple, the line as it goes on the wire
     */
    public function withDefaultHeaders(array $headers): static
    {
        $missing = $headers;

        foreach ($headers as $lower => $_) {
            if (isset($this->names[$lower]) || isset($this->defaults[$lower])) {
                unset($missing[$lower]);
            }
        }

        if ($missing === []) {
            return $this;
        }

        $new = clone $this;
        $new->defaults = $this->defaults === [] ? $missing : $this->defaults + $missing;

        return $new;
    }

    #[\Override]
    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    #[\Override]
    public function withProtocolVersion(string $version): static
    {
        if (preg_match('@^\d+(?:\.\d+)?$@D', $version) !== 1) {
            throw new InvalidArgumentException('Protocol version must be a valid HTTP version number');
        }

        if ($this->protocol === $version) {
            return $this;
        }

        $new = clone $this;
        $new->protocol = $version;

        return $new;
    }

    /**
     * @return array<string, list<string>>
     */
    #[\Override]
    public function getHeaders(): array
    {
        $this->fold();

        return $this->headers;
    }

    #[\Override]
    public function hasHeader(string $name): bool
    {
        $lower = strtolower($name);

        return isset($this->names[$lower]) || isset($this->defaults[$lower]);
    }

    /**
     * hasHeader() for a name already in lower case, for the server writing
     * the head, which asks about names it holds in that form.
     */
    public function carries(string $lower): bool
    {
        return isset($this->names[$lower]) || isset($this->defaults[$lower]);
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getHeader(string $name): array
    {
        $lower = strtolower($name);
        $stored = $this->names[$lower] ?? null;

        if ($stored !== null) {
            // @phpstan-ignore offsetAccess.notFound ($this->names indexes $this->headers)
            return $this->headers[$stored];
        }

        return isset($this->defaults[$lower]) ? [$this->defaults[$lower][1]] : [];
    }

    #[\Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    /**
     * Replaces the header, moving it to the end, as Nyholm does.
     *
     * @param string|int|float|array<string|int|float> $value
     */
    #[\Override]
    public function withHeader(string $name, $value): static
    {
        $values = self::values($name, $value);
        $lower = strtolower($name);
        $new = clone $this;
        $new->fold();

        if (isset($new->names[$lower])) {
            unset($new->headers[$new->names[$lower]], $new->lines[$lower]);
        }

        $new->set($name, $lower, $values);

        return $new;
    }

    /**
     * Appends to the header in its place, under the name it has, as
     * Nyholm does.
     *
     * @param string|int|float|array<string|int|float> $value
     */
    #[\Override]
    public function withAddedHeader(string $name, $value): static
    {
        $new = clone $this;
        $new->fold();
        $new->add($name, $value);

        return $new;
    }

    #[\Override]
    public function withoutHeader(string $name): static
    {
        $lower = strtolower($name);

        if (!isset($this->names[$lower]) && !isset($this->defaults[$lower])) {
            return $this;
        }

        $new = clone $this;
        $new->fold();
        // @phpstan-ignore offsetAccess.notFound (fold() moved a default into $names, so one of the two checks above put $lower there)
        unset($new->headers[$new->names[$lower]], $new->names[$lower], $new->lines[$lower]);

        return $new;
    }

    /**
     * The body as a string: the stream's contents once getBody() or
     * withBody() made one, else the string it was built with, without
     * building a stream to read it through.
     */
    public function contents(): string
    {
        return $this->stream === null ? $this->body : (string) $this->stream;
    }

    #[\Override]
    public function getBody(): StreamInterface
    {
        return $this->stream ??= new StringStream($this->body);
    }

    #[\Override]
    public function withBody(StreamInterface $body): static
    {
        if ($body === $this->stream) {
            return $this;
        }

        $new = clone $this;
        $new->stream = $body;

        return $new;
    }

    #[\Override]
    public function getStatusCode(): int
    {
        return $this->status;
    }

    #[\Override]
    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        if ($code < 100 || $code > 599) {
            throw new InvalidArgumentException(\sprintf('Status code has to be an integer between 100 and 599. A status code of %d was given', $code));
        }

        $reason = $reasonPhrase === '' ? self::defaultPhrase($code) : $reasonPhrase;

        if (preg_match(self::VALUE, $reason) !== 1) {
            throw new InvalidArgumentException('Reason phrase must be a valid HTTP reason phrase');
        }

        $new = clone $this;
        $new->status = $code;
        $new->reason = $reason;

        return $new;
    }

    #[\Override]
    public function getReasonPhrase(): string
    {
        return $this->reason;
    }

    /**
     * Moves the default headers into the header tables, after the
     * response's own, in the block's order: what each accessor already
     * answered, now held where every edit reads it. Changes nothing
     * observable, so a read may fold its own instance.
     */
    private function fold(): void
    {
        foreach ($this->defaults as $lower => [$name, $value, $line]) {
            $this->names[$lower] = $name;
            $this->headers[$name] = [$value];
            $this->lines[$lower] = $line;
        }

        $this->defaults = [];
    }

    /**
     * @param string|int|float|array<string|int|float> $value
     */
    private function add(string $name, mixed $value): void
    {
        $values = self::values($name, $value);
        $lower = strtolower($name);
        $stored = $this->names[$lower] ?? null;

        if ($stored === null) {
            $this->set($name, $lower, $values);

            return;
        }

        // @phpstan-ignore offsetAccess.notFound ($this->names indexes $this->headers)
        $this->set($stored, $lower, [...$this->headers[$stored], ...$values]);
    }

    /**
     * @param list<string> $values
     */
    private function set(string $name, string $lower, array $values): void
    {
        $this->names[$lower] = $name;
        $this->headers[$name] = $values;
        $lines = '';

        foreach ($values as $value) {
            $lines .= "{$name}: {$value}\r\n";
        }

        $this->lines[$lower] = $lines;
    }

    /**
     * The header's values, each trimmed, refused unless the name is a
     * token and every value a field value: Nyholm's rule.
     *
     * @return list<string>
     */
    private static function values(string $name, mixed $value): array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('Header name must be an RFC 7230 compatible string');
        }

        if (\is_array($value) && $value === []) {
            throw new InvalidArgumentException('Header values must be a string or an array of strings, empty array given');
        }

        $values = [];

        foreach (\is_array($value) ? $value : [$value] as $item) {
            if ((!is_numeric($item) && !\is_string($item)) || preg_match(self::VALUE, (string) $item) !== 1) {
                throw new InvalidArgumentException('Header values must be RFC 7230 compatible strings');
            }

            $values[] = trim((string) $item, " \t");
        }

        return $values;
    }

    /**
     * The reason phrase a status carries when none is given, Nyholm's.
     * Cached per status a response may carry, so the cache holds at most
     * one phrase for each of them.
     */
    public static function defaultPhrase(int $status): string
    {
        if ($status < 100 || $status > 599) {
            return '';
        }

        return self::$phrases[$status] ??= (new Response($status))->getReasonPhrase();
    }
}
