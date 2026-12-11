<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ReadableBuffer;
use Amp\Http\Server\Request;
use Kinetis\AmphpAdapter\MessageMapper;
use Kinetis\AmphpAdapter\RequestBodyStream;
use Kinetis\AmphpAdapter\Tests\Fixtures\FakeClient;
use Kinetis\AmphpAdapter\UnreadableHostException;
use Kinetis\Http\StringStream;
use Kinetis\Http\TrustedProxies;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;

/**
 * The mapped URI against the one the component-by-component construction
 * builds for the same request: scheme, host, port, path, query and the
 * request target must not differ.
 */
final class MessageMapperTest extends TestCase
{
    private const string TRUSTED_PEER = '10.0.0.5';

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function requests(): iterable
    {
        yield 'a host with no port' => ['GET', 'http://example.com/plaintext', ['Host' => 'example.com']];
        // amphp's driver fills its own URI's port from the listener when
        // the Host header names none; the Host header still decides.
        yield 'the listener port amphp adds' => ['GET', 'http://example.com:8080/json', ['Host' => 'example.com']];
        yield 'a host with a port' =>['GET', 'http://example.com:8080/users/42', ['Host' => 'example.com:8080']];
        yield 'http on its default port' => ['GET', 'http://example.com/', ['Host' => 'example.com:80']];
        yield 'a query' => ['GET', 'http://example.com/search?q=a+b&tag%5B%5D=x', ['Host' => 'Example.COM']];
        yield 'an IPv6 host with a port' => ['GET', 'http://[::1]:8080/json', ['Host' => '[::1]:8080']];
        yield 'an IPv6 host alone' => ['GET', 'http://[::1]/json?x=1', ['Host' => '[::1]']];
        yield 'an empty path' => ['OPTIONS', 'http://example.com', ['Host' => 'example.com']];
        yield 'a path starting with two slashes' => ['GET', 'http://example.com//a/b', ['Host' => 'example.com']];
        yield 'characters the path filter encodes' => ['GET', 'http://example.com/a%zz/b', ['Host' => 'example.com']];
        yield 'no Host header' => ['GET', 'http://example.com/no-host?a=1', []];
        yield 'an empty Host header' => ['GET', 'http://example.com/empty-host', ['Host' => '']];
        yield 'https from a trusted proxy' => ['GET', 'http://example.com/', [
            'Host' => 'example.com',
            'X-Forwarded-Proto' => 'https',
        ]];
        yield 'https on its default port' => ['GET', 'http://example.com:443/', [
            'Host' => 'example.com:443',
            'X-Forwarded-Proto' => 'https',
        ]];
        yield 'https on the http default port' => ['GET', 'http://example.com/', [
            'Host' => 'example.com:80',
            'X-Forwarded-Proto' => 'https',
        ]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requests')]
    public function test_the_uri_is_the_one_the_component_construction_builds(
        string $method,
        string $requestUri,
        array $headers,
    ): void {
        $request = new Request(new FakeClient(self::TRUSTED_PEER), $method, new Uri($requestUri), $headers);
        $proxies = TrustedProxies::fromList(['10.0.0.0/8']);

        $mapped = MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), $proxies);
        $expected = self::componentUri($request, $proxies);

        self::assertSame((string) $expected, (string) $mapped->getUri());
        self::assertSame($expected->getScheme(), $mapped->getUri()->getScheme());
        self::assertSame($expected->getHost(), $mapped->getUri()->getHost());
        self::assertSame($expected->getPort(), $mapped->getUri()->getPort());
        self::assertSame($expected->getPath(), $mapped->getUri()->getPath());
        self::assertSame($expected->getQuery(), $mapped->getUri()->getQuery());

        $path = $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();
        // An empty path is amphp's reading of the asterisk-form `*`.
        self::assertSame($path === '' ? '*' : $path . ($query !== '' ? '?' . $query : ''), $mapped->getRequestTarget());
    }

    /**
     * @return iterable<string, array{string, string, string, ?int, string}>
     */
    public static function literalUris(): iterable
    {
        yield 'an IPv6 host with a port' => ['http://[2001:db8::1]:8443/json', '[2001:db8::1]:8443', '[2001:db8::1]', 8443, '/json'];
        yield 'percent-encoded path bytes' => ['http://example.com/files/a%2Fb%20c%41', 'example.com', 'example.com', null, '/files/a%2Fb%20c%41'];
        yield 'a punycode host' => ['http://xn--bcher-kva.example/', 'xn--bcher-kva.example', 'xn--bcher-kva.example', null, '/'];
    }

    #[DataProvider('literalUris')]
    public function test_the_uri_keeps_what_the_client_sent(
        string $requestUri,
        string $hostHeader,
        string $host,
        ?int $port,
        string $target,
    ): void {
        $request = new Request(new FakeClient(), 'GET', new Uri($requestUri), ['Host' => $hostHeader]);

        $mapped = MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), TrustedProxies::fromList([]));

        self::assertSame($host, $mapped->getUri()->getHost());
        self::assertSame($port, $mapped->getUri()->getPort());
        self::assertSame($target, $mapped->getUri()->getPath());
        self::assertSame($target, $mapped->getRequestTarget());
        self::assertSame($target, $mapped->getServerParams()['REQUEST_URI'] ?? null);
    }

    public function test_a_host_port_no_uri_can_hold_is_refused(): void
    {
        $request = new Request(new FakeClient(), 'GET', new Uri('http://example.com/'), ['Host' => 'example.com:70000']);

        $this->expectException(UnreadableHostException::class);
        MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), TrustedProxies::fromList([]));
    }

    public function test_the_response_headers_keep_their_case_values_and_order(): void
    {
        $response = (new Response(200, ['Content-Type' => 'application/json', 'X-Multi' => ['a', 'b']], new StringStream('{}')))
            ->withAddedHeader('Set-Cookie', 'a=1; Path=/')
            ->withAddedHeader('Set-Cookie', 'b=2')
            ->withHeader('x-single', 'only');

        $amphp = MessageMapper::toAmphpResponse($response);

        self::assertSame([
            ['content-length', '2'],
            ['Content-Type', 'application/json'],
            ['X-Multi', 'a'],
            ['X-Multi', 'b'],
            ['Set-Cookie', 'a=1; Path=/'],
            ['Set-Cookie', 'b=2'],
            ['x-single', 'only'],
        ], $amphp->getHeaderPairs());
        self::assertSame(['a', 'b'], array_keys($amphp->getCookies()));
    }

    /**
     * The construction the mapper replaced: each component applied with its
     * own with*() call, the authority split from the Host header.
     */
    private static function componentUri(Request $request, TrustedProxies $proxies): UriInterface
    {
        $scheme = $proxies->forwardedScheme(
            self::TRUSTED_PEER,
            implode(', ', $request->getHeaderArray('x-forwarded-proto')),
        ) ?? 'http';
        $uri = (new Uri())->withScheme($scheme)
            ->withPath($request->getUri()->getPath())
            ->withQuery($request->getUri()->getQuery());
        $declaredHost = $request->getHeader('host');

        if ($declaredHost !== null && $declaredHost !== '') {
            $host = $declaredHost;
            $port = null;

            if (preg_match('/^(.+):(\d+)$/', $declaredHost, $matches) === 1) {
                $host = $matches[1];
                $port = (int) $matches[2];
            }

            $uri = $uri->withHost($host)->withPort($port);
        }

        return $uri;
    }
}
