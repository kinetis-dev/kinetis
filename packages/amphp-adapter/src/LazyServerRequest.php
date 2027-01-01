<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter;

use Amp\Http\Server\Request;
use Amp\Socket\InternetAddress;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * The PSR-7 view of one amphp request that {@see MessageMapper} builds.
 * Method, URI, request target and request time are settled when it is
 * built; headers, query, cookie and server parameters are read from the
 * amphp request the first time they are asked for.
 *
 * An attribute change clones this view. Any other with*() call builds
 * the equivalent Nyholm request once, applies the change to it, and
 * returns a clone that answers everything from that Nyholm request.
 *
 * @internal
 */
final class LazyServerRequest implements ServerRequestInterface
{
    /** Set once a with*() call other than an attribute change was made. */
    private ?ServerRequestInterface $delegate = null;

    /** @var array<string, list<string>>|null */
    private ?array $headers = null;

    /** @var array<string, string> lower-case name => name as stored */
    private array $headerNames = [];

    /** @var array<array-key, mixed>|null */
    private ?array $queryParams = null;

    /** @var array<string, string>|null */
    private ?array $cookieParams = null;

    /** @var array<string, mixed>|null */
    private ?array $serverParams = null;

    /** @var array<string, mixed> */
    private array $attributes = [];

    public function __construct(
        private readonly Request $request,
        private readonly RequestBodyStream $body,
        private readonly string $method,
        private readonly UriInterface $uri,
        private readonly string $requestTarget,
        private readonly string $query,
        private readonly float $requestTime,
    ) {}

    #[\Override]
    public function getProtocolVersion(): string
    {
        return $this->delegate?->getProtocolVersion() ?? $this->request->getProtocolVersion();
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

        return $this->headers ??= $this->foldHeaders();
    }

    #[\Override]
    public function hasHeader(string $name): bool
    {
        if ($this->delegate !== null) {
            return $this->delegate->hasHeader($name);
        }

        $this->headers ??= $this->foldHeaders();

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

        $this->headers ??= $this->foldHeaders();
        $stored = $this->headerNames[strtolower($name)] ?? null;

        return $stored === null ? [] : $this->headers[$stored] ?? [];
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
        return $this->delegate?->getBody() ?? $this->body;
    }

    #[\Override]
    public function withBody(StreamInterface $body): static
    {
        return $this->delegating($this->nyholm()->withBody($body));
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
        return $this->delegate?->getUri() ?? $this->uri;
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
        return $this->delegate?->getUploadedFiles() ?? [];
    }

    /**
     * @param array<array-key, mixed> $uploadedFiles
     */
    #[\Override]
    public function withUploadedFiles(array $uploadedFiles): static
    {
        return $this->delegating($this->nyholm()->withUploadedFiles($uploadedFiles));
    }

    /**
     * @return array<array-key, mixed>|object|null
     */
    #[\Override]
    public function getParsedBody()
    {
        return $this->delegate?->getParsedBody();
    }

    /**
     * @param array<array-key, mixed>|object|null $data
     */
    #[\Override]
    public function withParsedBody($data): static
    {
        return $this->delegating($this->nyholm()->withParsedBody($data));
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
            $this->uri,
            $this->getHeaders(),
            $this->body,
            $this->getProtocolVersion(),
            $this->getServerParams(),
        );

        if ($psr->getRequestTarget() !== $this->requestTarget) {
            $psr = $psr->withRequestTarget($this->requestTarget);
        }

        $psr = $psr->withQueryParams($this->getQueryParams())->withCookieParams($this->getCookieParams());

        foreach ($this->attributes as $name => $value) {
            $psr = $psr->withAttribute($name, $value);
        }

        return $psr;
    }

    /**
     * One value per header name, joined the way RFC 9110 §5.3 allows:
     * `, ` for a repeated field, `; ` for `Cookie` (RFC 6265 §5.4).
     * Names keep the case the client sent first; lookup ignores case.
     *
     * @return array<string, list<string>>
     */
    private function foldHeaders(): array
    {
        /** @var array<string, array{string, list<string>}> $byName */
        $byName = [];

        foreach ($this->request->getHeaderPairs() as [$name, $value]) {
            $key = strtolower($name);
            $byName[$key] ??= [$name, []];
            $byName[$key][1][] = $value;
        }

        $headers = [];

        foreach ($byName as $key => [$name, $values]) {
            $headers[$name] = [implode($key === 'cookie' ? '; ' : ', ', $values)];
            $this->headerNames[$key] = $name;
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildServerParams(): array
    {
        $client = $this->request->getClient();
        $remote = $client->getRemoteAddress();
        $local = $client->getLocalAddress();

        $serverParams = [
            'REQUEST_METHOD' => $this->method,
            'REQUEST_URI' => $this->requestTarget,
            'QUERY_STRING' => $this->query,
            'SERVER_PROTOCOL' => 'HTTP/' . $this->request->getProtocolVersion(),
            'REQUEST_TIME' => (int) $this->requestTime,
            'REQUEST_TIME_FLOAT' => $this->requestTime,
        ];

        if ($remote instanceof InternetAddress) {
            $serverParams['REMOTE_ADDR'] = $remote->getAddress();
            $serverParams['REMOTE_PORT'] = $remote->getPort();
        }

        if ($local instanceof InternetAddress) {
            $serverParams['SERVER_ADDR'] = $local->getAddress();
            $serverParams['SERVER_PORT'] = $local->getPort();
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
            $equals = strpos($pair, '=');

            if ($equals === false) {
                continue;
            }

            $name = trim(substr($pair, 0, $equals));
            $value = substr($pair, $equals + 1);

            if ($name === '' || array_key_exists($name, $cookies)) {
                continue;
            }

            $cookies[$name] = urldecode(trim($value));
        }

        return $cookies;
    }
}
