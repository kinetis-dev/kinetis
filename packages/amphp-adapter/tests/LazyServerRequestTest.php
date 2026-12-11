<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ReadableBuffer;
use Amp\Http\Server\Request;
use Kinetis\AmphpAdapter\LazyServerRequest;
use Kinetis\AmphpAdapter\MessageMapper;
use Kinetis\AmphpAdapter\RequestBodyStream;
use Kinetis\AmphpAdapter\Tests\Fixtures\FakeClient;
use Kinetis\AmphpAdapter\UnreadableHostException;
use Kinetis\Http\Exception\UntrustedForwardedHeaderException;
use Kinetis\Http\TrustedProxies;
use League\Uri\Http;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The request {@see MessageMapper} hands the application: what it settles
 * when it is built, what it reads on first use, and the PSR-7 immutability
 * of every with*() call.
 */
final class LazyServerRequestTest extends TestCase
{
    public function test_headers_are_folded_once_per_name_and_looked_up_ignoring_case(): void
    {
        $request = self::request('GET', '/json');
        $request->addHeader('Accept', 'text/html');
        $request->addHeader('accept', 'application/json');
        $request->addHeader('X-Trace', 'abc');
        $request->addHeader('Cookie', 'a=1');
        $request->addHeader('cookie', 'b=2');

        $mapped = self::map($request);

        self::assertInstanceOf(LazyServerRequest::class, $mapped);
        self::assertSame([
            'Host' => ['example.com'],
            'Accept' => ['text/html, application/json'],
            'X-Trace' => ['abc'],
            'Cookie' => ['a=1; b=2'],
        ], $mapped->getHeaders());
        self::assertSame(['text/html, application/json'], $mapped->getHeader('ACCEPT'));
        self::assertSame('abc', $mapped->getHeaderLine('x-trace'));
        self::assertTrue($mapped->hasHeader('x-TRACE'));
        self::assertFalse($mapped->hasHeader('X-Missing'));
        self::assertSame([], $mapped->getHeader('X-Missing'));
        self::assertSame('', $mapped->getHeaderLine('X-Missing'));
    }

    public function test_cookie_params_follow_php_cookie_parsing_over_every_cookie_header(): void
    {
        $request = self::request('GET', '/');
        $request->addHeader('Cookie', 'session=a%20b; theme=dark');
        $request->addHeader('Cookie', 'session=second; flag; =x; empty=');

        $mapped = self::map($request);

        self::assertSame('session=a%20b; theme=dark; session=second; flag; =x; empty=', $mapped->getHeaderLine('Cookie'));
        self::assertSame(['session' => 'a b', 'theme' => 'dark', 'empty' => ''], $mapped->getCookieParams());
        self::assertSame([], self::map(self::request('GET', '/'))->getCookieParams());
    }

    public function test_query_params_are_parsed_from_the_query_string(): void
    {
        $mapped = self::map(self::request('GET', '/search?q=a+b&tag%5B%5D=x&tag%5B%5D=y'));

        self::assertSame(['q' => 'a b', 'tag' => ['x', 'y']], $mapped->getQueryParams());
        self::assertSame('q=a+b&tag%5B%5D=x&tag%5B%5D=y', $mapped->getServerParams()['QUERY_STRING'] ?? null);
        self::assertSame([], self::map(self::request('GET', '/'))->getQueryParams());
    }

    public function test_an_asterisk_form_target_reads_as_an_asterisk_before_and_after_a_with_call(): void
    {
        $mapped = self::map(new Request(new FakeClient(), 'OPTIONS', Http::new('http://example.com'), ['Host' => 'example.com']));

        self::assertSame('*', $mapped->getRequestTarget());
        self::assertSame('*', $mapped->getServerParams()['REQUEST_URI'] ?? null);
        self::assertSame('*', $mapped->withHeader('X-Probe', '1')->getRequestTarget());
    }

    public function test_server_params_carry_the_peer_and_the_time_the_request_was_mapped(): void
    {
        $before = microtime(true);
        $mapped = self::map(new Request(new FakeClient('192.0.2.7', 51000), 'POST', Http::new('http://example.com/a?x=1'), ['Host' => 'example.com'], '', '1.0'));
        $after = microtime(true);
        usleep(20_000);

        $params = $mapped->getServerParams();

        self::assertSame('POST', $params['REQUEST_METHOD'] ?? null);
        self::assertSame('/a?x=1', $params['REQUEST_URI'] ?? null);
        self::assertSame('HTTP/1.0', $params['SERVER_PROTOCOL'] ?? null);
        self::assertSame('192.0.2.7', $params['REMOTE_ADDR'] ?? null);
        self::assertSame(51000, $params['REMOTE_PORT'] ?? null);
        self::assertIsFloat($params['REQUEST_TIME_FLOAT'] ?? null);
        self::assertGreaterThanOrEqual($before, $params['REQUEST_TIME_FLOAT']);
        self::assertLessThanOrEqual($after, $params['REQUEST_TIME_FLOAT']);
        self::assertSame((int) $params['REQUEST_TIME_FLOAT'], $params['REQUEST_TIME'] ?? null);
    }

    public function test_an_unreadable_host_is_refused_when_the_request_is_mapped(): void
    {
        $request = new Request(new FakeClient(), 'GET', Http::new('http://example.com/'), ['Host' => 'example.com:65536']);

        $this->expectException(UnreadableHostException::class);
        MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), TrustedProxies::fromList([]));
    }

    public function test_the_highest_port_is_kept(): void
    {
        $mapped = self::map(new Request(new FakeClient(), 'GET', Http::new('http://example.com/'), ['Host' => 'example.com:65535']));

        self::assertSame(65535, $mapped->getUri()->getPort());
    }

    public function test_an_unreadable_forwarded_scheme_is_refused_when_the_request_is_mapped(): void
    {
        $request = new Request(new FakeClient('10.0.0.5'), 'GET', Http::new('http://example.com/'), [
            'Host' => 'example.com',
            'X-Forwarded-Proto' => 'https, http',
        ]);

        $this->expectException(UntrustedForwardedHeaderException::class);
        MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), TrustedProxies::fromList(['10.0.0.0/8']));
    }

    public function test_a_header_name_no_psr7_request_can_carry_is_refused_when_the_request_is_mapped(): void
    {
        // amphp's header parser admits a field name with a byte past 0x7F,
        // and HttpMessage checks names only with assert(), which production
        // disables. The request is built the same way.
        $request = self::request('GET', '/');
        $assertions = ini_get('zend.assertions');
        if ($assertions === '1') {
            ini_set('zend.assertions', '0');
        }
        try {
            $request->addHeader("X-Caf\xC3\xA9", 'latte');
        } finally {
            if ($assertions === '1') {
                ini_set('zend.assertions', '1');
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Header name must be an RFC 7230 compatible string');
        self::map($request);
    }

    public function test_the_body_is_the_stream_the_mapper_was_given(): void
    {
        $body = new RequestBodyStream(new ReadableBuffer('raw'));
        $mapped = MessageMapper::toServerRequest(self::request('POST', '/'), $body, TrustedProxies::fromList([]));

        self::assertSame($body, $mapped->getBody());
        self::assertSame($body, $mapped->withAttribute('a', 1)->getBody());
        self::assertSame($body, $mapped->withHeader('X-Probe', '1')->getBody());
        self::assertNull($mapped->getParsedBody());
        self::assertSame([], $mapped->getUploadedFiles());
    }

    public function test_attributes_change_a_clone_and_leave_the_original_unchanged(): void
    {
        $mapped = self::map(self::request('GET', '/'));

        $first = $mapped->withAttribute('request-id', 'r1');
        $second = $first->withAttribute('route', null);

        self::assertInstanceOf(LazyServerRequest::class, $second);
        self::assertSame([], $mapped->getAttributes());
        self::assertSame(['request-id' => 'r1'], $first->getAttributes());
        self::assertSame(['request-id' => 'r1', 'route' => null], $second->getAttributes());
        self::assertNull($second->getAttribute('route', 'default'));
        self::assertSame('default', $first->getAttribute('route', 'default'));
        self::assertSame(['route' => null], $second->withoutAttribute('request-id')->getAttributes());
        self::assertSame($first, $first->withoutAttribute('missing'));
        self::assertSame(['request-id' => 'r1', 'route' => null], $second->getAttributes());
    }

    public function test_a_with_call_returns_a_request_carrying_everything_and_leaves_the_original_unchanged(): void
    {
        $request = new Request(new FakeClient('192.0.2.7'), 'GET', Http::new('http://example.com/a?q=1'), [
            'Host' => 'example.com',
            'Accept' => 'application/json',
            'Cookie' => 'session=s1',
        ]);
        $mapped = self::map($request)->withAttribute('route', '/a');
        $headers = $mapped->getHeaders();

        $changed = $mapped->withHeader('Accept', 'text/html');

        self::assertInstanceOf(LazyServerRequest::class, $changed);
        self::assertSame('text/html', $changed->getHeaderLine('Accept'));
        self::assertSame(['Host' => ['example.com'], 'Cookie' => ['session=s1'], 'Accept' => ['text/html']], $changed->getHeaders());
        self::assertTrue($changed->hasHeader('accept'));
        self::assertSame('application/json', $mapped->getHeaderLine('Accept'));
        self::assertSame($headers, $mapped->getHeaders());
        self::assertSame(['route' => '/a'], $changed->getAttributes());
        self::assertSame(['q' => '1'], $changed->getQueryParams());
        self::assertSame(['session' => 's1'], $changed->getCookieParams());
        self::assertSame($mapped->getServerParams(), $changed->getServerParams());
        self::assertSame('/a?q=1', $changed->getRequestTarget());
        self::assertSame($mapped->getUri(), $changed->getUri());
        self::assertSame('GET', $changed->getMethod());
        self::assertSame('1.1', $changed->getProtocolVersion());

        self::assertWithLeavesOriginal($mapped, $mapped->withAddedHeader('Accept', 'text/plain'));
        self::assertWithLeavesOriginal($mapped, $mapped->withoutHeader('Accept'));
        self::assertWithLeavesOriginal($mapped, $mapped->withQueryParams(['q' => '2']));
        self::assertWithLeavesOriginal($mapped, $mapped->withCookieParams([]));
        self::assertWithLeavesOriginal($mapped, $mapped->withParsedBody(['a' => 1]));
        self::assertWithLeavesOriginal($mapped, $mapped->withUploadedFiles([]));
        self::assertWithLeavesOriginal($mapped, $mapped->withMethod('POST'));
        self::assertWithLeavesOriginal($mapped, $mapped->withRequestTarget('/other'));
        self::assertWithLeavesOriginal($mapped, $mapped->withProtocolVersion('1.0'));
        self::assertWithLeavesOriginal($mapped, $mapped->withUri($mapped->getUri()->withPath('/b')));
        self::assertWithLeavesOriginal($mapped, $mapped->withBody(new RequestBodyStream(new ReadableBuffer('x'))));

        self::assertSame('application/json', $mapped->getHeaderLine('Accept'));
        self::assertSame(['q' => '1'], $mapped->getQueryParams());
        self::assertSame(['session' => 's1'], $mapped->getCookieParams());
        self::assertNull($mapped->getParsedBody());
        self::assertSame('GET', $mapped->getMethod());
        self::assertSame('/a?q=1', $mapped->getRequestTarget());
        self::assertSame('1.1', $mapped->getProtocolVersion());
        self::assertSame('/a', $mapped->getUri()->getPath());
        self::assertSame(['route' => '/a'], $mapped->getAttributes());
    }

    public function test_changes_after_the_first_with_call_apply_to_that_request_alone(): void
    {
        $mapped = self::map(self::request('GET', '/a?q=1'));
        $changed = $mapped->withParsedBody(['name' => 'x'])->withAttribute('route', '/a');

        $more = $changed->withHeader('X-Probe', '1')->withQueryParams(['q' => '2'])->withAttribute('user', 7);
        $less = $more->withoutAttribute('route');

        self::assertSame(['name' => 'x'], $more->getParsedBody());
        self::assertSame('1', $more->getHeaderLine('x-probe'));
        self::assertTrue($more->hasHeader('X-PROBE'));
        self::assertFalse($more->withoutHeader('x-probe')->hasHeader('X-Probe'));
        self::assertSame(['q' => '2'], $more->getQueryParams());
        self::assertSame(['route' => '/a', 'user' => 7], $more->getAttributes());
        self::assertSame(7, $more->getAttribute('user'));
        self::assertSame(['user' => 7], $less->getAttributes());
        self::assertSame('none', $less->getAttribute('route', 'none'));

        self::assertSame(['route' => '/a'], $changed->getAttributes());
        self::assertFalse($changed->hasHeader('X-Probe'));
        self::assertSame(['q' => '1'], $changed->getQueryParams());
        self::assertSame([], $mapped->getAttributes());
        self::assertNull($mapped->getParsedBody());
    }

    private static function assertWithLeavesOriginal(ServerRequestInterface $original, object $changed): void
    {
        self::assertNotSame($original, $changed);
        self::assertInstanceOf(LazyServerRequest::class, $changed);
        self::assertSame(['route' => '/a'], $changed->getAttributes());
    }

    private static function request(string $method, string $target): Request
    {
        return new Request(new FakeClient(), $method, Http::new('http://example.com' . $target), ['Host' => 'example.com']);
    }

    private static function map(Request $request): ServerRequestInterface
    {
        return MessageMapper::toServerRequest($request, new RequestBodyStream(new ReadableBuffer('')), TrustedProxies::fromList(['10.0.0.0/8']));
    }
}
