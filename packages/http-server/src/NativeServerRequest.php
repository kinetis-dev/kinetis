<?php

declare(strict_types=1);

namespace Kinetis\HttpServer;

use Kinetis\Http\StringStream;
use Kinetis\Runtime\BodylessRequestInterface;
use Kinetis\Runtime\PathRequestInterface;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * The PSR-7 view of one parsed request that {@see Server::request()}
 * builds. Method, scheme, request target, headers and request time are
 * settled when it is built, the headers as {@see RequestParser} folded
 * them; the URI, the query, cookie and server parameters and the body
 * stream are built from the parsed request the first time they are asked
 * for.
 *
 * A change of attribute, body, parsed body or uploaded files clones this
 * view. Any other with*() call builds the equivalent Nyholm request once,
 * applies the change to it, and returns a clone that answers everything
 * from that Nyholm request.
 *
 * @internal
 */
final class NativeServerRequest implements ServerRequestInterface, BodylessRequestInterface, PathRequestInterface
{
    /** The bytes a parsed path may hold for `Uri` to read it back unchanged: unreserved, sub-delims, `:`, `@`, `/` and `%`. */
    private const string URI_PATH_BYTES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~!$&\'()*+,;=:@/%';

    /** Set once a with*() call other than an attribute change was made. */
    private ?ServerRequestInterface $delegate = null;

    /** @var array<string, list<string>> */
    private readonly array $headers;

    /** @var array<string, string> lower-case name => name as stored */
    private readonly array $headerNames;

    /** @var array<array-key, mixed>|null */
    private ?array $queryParams = null;

    /** @var array<string, string>|null */
    private ?array $cookieParams = null;

    /** @var array<string, mixed>|null */
    private ?array $serverParams = null;

    /** @var array<string, mixed> */
    private array $attributes = [];

    private ?StreamInterface $bodyStream = null;

    /** @var array<array-key, mixed>|object|null */
    private array|object|null $parsedBody = null;

    /** @var array<array-key, mixed> */
    private array $uploadedFiles = [];

    private ?UriInterface $uri = null;

    private readonly string $method;

    private readonly string $requestTarget;

    private readonly string $query;

    public function __construct(
        private readonly ParsedHead $head,
        private readonly string $body,
        private readonly Connection $connection,
        private readonly string $scheme,
        private readonly float $requestTime,
    ) {
        $this->method = $head->method;
        $this->requestTarget = $head->requestTarget;
        $this->query = $head->query;
        $this->headers = $head->headers;
        $this->headerNames = $head->headerNames;
    }

    #[\Override]
    public function getProtocolVersion(): string
    {
        return $this->delegate?->getProtocolVersion() ?? $this->head->protocolVersion;
    }

    #[\Override]
    public function withProtocolVersion(string $version): static
    {
        return $this->delegating($this->nyholm()->withProtocolVersion($version));
    }

    /**
     * @return array<string, list<string>>
     */
    #[\Override]
    public function getHeaders(): array
    {
        if ($this->delegate !== null) {
            /** @var array<string, list<string>> */
            return $this->delegate->getHeaders();
        }

        return $this->headers;
    }

    #[\Override]
    public function hasHeader(string $name): bool
    {
        if ($this->delegate !== null) {
            return $this->delegate->hasHeader($name);
        }

        return isset($this->headerNames[strtolower($name)]);
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getHeader(string $name): array
    {
        if ($this->delegate !== null) {
            /** @var list<string> */
            return $this->delegate->getHeader($name);
        }

        $stored = $this->headerNames[strtolower($name)] ?? null;

        return $stored === null ? [] : $this->headers[$stored];
    }

    #[\Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    #[\Override]
    public function withHeader(string $name, $value): static
    {
        return $this->delegating($this->nyholm()->withHeader($name, $value));
    }

    #[\Override]
    public function withAddedHeader(string $name, $value): static
    {
        return $this->delegating($this->nyholm()->withAddedHeader($name, $value));
    }

    #[\Override]
    public function withoutHeader(string $name): static
    {
        return $this->delegating($this->nyholm()->withoutHeader($name));
    }

    #[\Override]
    public function getBody(): StreamInterface
    {
        return $this->delegate?->getBody() ?? ($this->bodyStream ??= new StringStream($this->body));
    }

    #[\Override]
    public function withBody(StreamInterface $body): static
    {
        if ($this->delegate !== null) {
            return $this->delegating($this->delegate->withBody($body));
        }

        $new = clone $this;
        $new->bodyStream = $body;

        return $new;
    }

    /**
     * Answered from the parsed request while no header has been changed:
     * no `Transfer-Encoding`, no `Content-Length` other than `0`, no
     * `Content-Type`, and a body that is empty, or a replacement stream
     * that is seekable and of size 0. False once a with*() call built the
     * Nyholm request.
     */
    #[\Override]
    public function isBodyless(): bool
    {
        if ($this->delegate !== null
            || isset($this->headerNames['transfer-encoding'])
            || isset($this->headerNames['content-type'])) {
            return false;
        }

        $length = $this->headerNames['content-length'] ?? null;

        if ($length !== null && $this->headers[$length] !== ['0']) {
            return false;
        }

        return $this->bodyStream === null
            ? $this->body === ''
            : $this->bodyStream->getSize() === 0 && $this->bodyStream->isSeekable();
    }

    #[\Override]
    public function getRequestTarget(): string
    {
        return $this->delegate?->getRequestTarget() ?? $this->requestTarget;
    }

    #[\Override]
    public function withRequestTarget(string $requestTarget): static
    {
        return $this->delegating($this->nyholm()->withRequestTarget($requestTarget));
    }

    #[\Override]
    public function getMethod(): string
    {
        return $this->delegate?->getMethod() ?? $this->method;
    }

    #[\Override]
    public function withMethod(string $method): static
    {
        return $this->delegating($this->nyholm()->withMethod($method));
    }

    #[\Override]
    public function getUri(): UriInterface
    {
        return $this->delegate?->getUri() ?? ($this->uri ??= $this->buildUri());
    }

    /**
     * The parsed path, while it is one `Uri` reads back unchanged: empty,
     * or starting with exactly one `/`, holding only the bytes the URI
     * keeps as they are, and every `%` starting an escape. Any other path
     * is read from the URI itself, as it is once a with*() call built the
     * Nyholm request.
     */
    #[\Override]
    public function uriPath(): string
    {
        $path = $this->head->path;

        if ($this->delegate !== null
            || ($path !== '' && ($path[0] !== '/' || ($path[1] ?? '') === '/'))
            || strspn($path, self::URI_PATH_BYTES) !== \strlen($path)
            || (str_contains($path, '%') && preg_match('~%(?![A-Fa-f0-9]{2})~', $path) === 1)) {
            return $this->getUri()->getPath();
        }

        return $path;
    }

    #[\Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        return $this->delegating($this->nyholm()->withUri($uri, $preserveHost));
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getServerParams(): array
    {
        return $this->delegate?->getServerParams() ?? ($this->serverParams ??= $this->buildServerParams());
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getCookieParams(): array
    {
        return $this->delegate?->getCookieParams()
            ?? ($this->cookieParams ??= self::cookieParams($this->getHeaderLine('Cookie')));
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    #[\Override]
    public function withCookieParams(array $cookies): static
    {
        return $this->delegating($this->nyholm()->withCookieParams($cookies));
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getQueryParams(): array
    {
        if ($this->delegate !== null) {
            return $this->delegate->getQueryParams();
        }

        if ($this->queryParams === null) {
            parse_str($this->query, $queryParams);
            $this->queryParams = $queryParams;
        }

        return $this->queryParams;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    #[\Override]
    public function withQueryParams(array $query): static
    {
        return $this->delegating($this->nyholm()->withQueryParams($query));
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getUploadedFiles(): array
    {
        return $this->delegate?->getUploadedFiles() ?? $this->uploadedFiles;
    }

    /**
     * @param array<array-key, mixed> $uploadedFiles
     */
    #[\Override]
    public function withUploadedFiles(array $uploadedFiles): static
    {
        if ($this->delegate !== null) {
            return $this->delegating($this->delegate->withUploadedFiles($uploadedFiles));
        }

        $new = clone $this;
        $new->uploadedFiles = $uploadedFiles;

        return $new;
    }

    /**
     * @return array<array-key, mixed>|object|null
     */
    #[\Override]
    public function getParsedBody()
    {
        return $this->delegate !== null ? $this->delegate->getParsedBody() : $this->parsedBody;
    }

    /**
     * @param array<array-key, mixed>|object|null $data
     */
    #[\Override]
    public function withParsedBody($data): static
    {
        if ($this->delegate !== null) {
            return $this->delegating($this->delegate->withParsedBody($data));
        }

        // What Nyholm's own withParsedBody() admits.
        if (!\is_array($data) && !\is_object($data) && $data !== null) {
            throw new \InvalidArgumentException('First parameter to withParsedBody MUST be object, array or null');
        }

        $new = clone $this;
        $new->parsedBody = $data;

        return $new;
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getAttributes(): array
    {
        return $this->delegate?->getAttributes() ?? $this->attributes;
    }

    #[\Override]
    public function getAttribute(string $name, mixed $default = null): mixed
    {
        if ($this->delegate !== null) {
            return $this->delegate->getAttribute($name, $default);
        }

        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    #[\Override]
    public function withAttribute(string $name, $value): static
    {
        if ($this->delegate !== null) {
            return $this->delegating($this->delegate->withAttribute($name, $value));
        }

        $new = clone $this;
        $new->attributes[$name] = $value;

        return $new;
    }

    #[\Override]
    public function withoutAttribute(string $name): static
    {
        if ($this->delegate !== null) {
            return $this->delegating($this->delegate->withoutAttribute($name));
        }

        if (!array_key_exists($name, $this->attributes)) {
            return $this;
        }

        $new = clone $this;
        unset($new->attributes[$name]);

        return $new;
    }

    private function delegating(ServerRequestInterface $delegate): static
    {
        $new = clone $this;
        $new->delegate = $delegate;

        return $new;
    }

    /**
     * The request a with*() call applies to: the Nyholm request already
     * built, or one built now carrying everything this view answers.
     */
    private function nyholm(): ServerRequestInterface
    {
        if ($this->delegate !== null) {
            return $this->delegate;
        }

        $psr = new ServerRequest(
            $this->method,
            $this->getUri(),
            $this->getHeaders(),
            $this->getBody(),
            $this->getProtocolVersion(),
            $this->getServerParams(),
        );

        if ($psr->getRequestTarget() !== $this->requestTarget) {
            $psr = $psr->withRequestTarget($this->requestTarget);
        }

        $psr = $psr->withQueryParams($this->getQueryParams())
            ->withCookieParams($this->getCookieParams())
            ->withParsedBody($this->parsedBody)
            ->withUploadedFiles($this->uploadedFiles);

        foreach ($this->attributes as $name => $value) {
            $psr = $psr->withAttribute($name, $value);
        }

        return $psr;
    }

    /**
     * The URI the request names, composed the way {@see Server::request()}
     * checked it can be: the parser admits only an authority without
     * userinfo and a target that starts with "/" (or is empty), so the
     * URI reads back that host, port, path and query.
     */
    private function buildUri(): UriInterface
    {
        $head = $this->head;

        return $head->authority !== null
            ? new Uri($this->scheme . '://' . $head->authority . $head->path . ($head->query !== '' ? '?' . $head->query : ''))
            : (new Uri())->withScheme($this->scheme)->withPath($head->path)->withQuery($head->query);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildServerParams(): array
    {
        [$remoteAddress, $remotePort, $localAddress, $localPort] = $this->connection->addresses();

        $serverParams = [
            'REQUEST_METHOD' => $this->method,
            'REQUEST_URI' => $this->requestTarget,
            'QUERY_STRING' => $this->query,
            'SERVER_PROTOCOL' => 'HTTP/' . $this->head->protocolVersion,
            'REQUEST_TIME' => (int) $this->requestTime,
            'REQUEST_TIME_FLOAT' => $this->requestTime,
        ];

        if ($remoteAddress !== null) {
            $serverParams['REMOTE_ADDR'] = $remoteAddress;
            $serverParams['REMOTE_PORT'] = $remotePort;
        }

        if ($localAddress !== null) {
            $serverParams['SERVER_ADDR'] = $localAddress;
            $serverParams['SERVER_PORT'] = $localPort;
        }

        return $serverParams;
    }

    /**
     * The `Cookie` header read the way PHP fills `$_COOKIE`: pairs split
     * on `;`, values URL-decoded, and the first of a repeated name kept.
     *
     * @return array<string, string>
     */
    private static function cookieParams(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);

            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);
            $name = trim($name);

            if ($name === '' || array_key_exists($name, $cookies)) {
                continue;
            }

            $cookies[$name] = urldecode(trim($value));
        }

        return $cookies;
    }
}
