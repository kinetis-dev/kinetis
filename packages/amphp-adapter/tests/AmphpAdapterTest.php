<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\Http\Server\Request;
use Kinetis\AmphpAdapter\AmphpAdapter;
use Kinetis\AmphpAdapter\InheritedServerSocketFactory;
use Kinetis\AmphpAdapter\ServerConfig;
use Kinetis\AmphpAdapter\Tests\Fixtures\FakeClient;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\StreamScopeLease;
use Kinetis\Http\StreamedResponse;
use Kinetis\Http\TrustedProxies;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\RuntimeAdapterInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * What AmphpAdapter::respond() does with one request, against a
 * fabricated amphp request; the conformance suite drives the same path
 * through a real server.
 */
final class AmphpAdapterTest extends TestCase
{
    public function test_it_never_collects_cycles_after_a_request(): void
    {
        self::assertFalse(self::adapter()->collectsCyclesAfterRequest());
    }

    public function test_the_request_reaches_the_handler_as_the_client_sent_it(): void
    {
        $seen = null;
        $client = new FakeClient('203.0.113.9', 50_123);

        self::adapter()->respond(
            new Request($client, 'POST', new Uri('http://example.com:8080/users/42?tag=a+b&tag=c'), [
                'Host' => 'example.com',
                'X-Dup' => ['first', 'second'],
                'Cookie' => ['a=1; b=x%20y', 'a=2'],
            ], 'payload'),
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = $request;
                $seen->getBody()->getContents();

                return new Response(204);
            },
        );

        self::assertInstanceOf(ServerRequestInterface::class, $seen);
        self::assertSame('POST', $seen->getMethod());
        self::assertSame('/users/42?tag=a+b&tag=c', $seen->getRequestTarget());
        self::assertSame('http', $seen->getUri()->getScheme());
        self::assertSame('example.com', $seen->getUri()->getHost());
        self::assertNull($seen->getUri()->getPort(), 'the authority is the Host header, not the listener port');
        self::assertSame(['tag' => 'c'], $seen->getQueryParams());
        self::assertSame('first, second', $seen->getHeaderLine('X-Dup'));
        self::assertSame('a=1; b=x%20y; a=2', $seen->getHeaderLine('Cookie'));
        self::assertSame(['a' => '1', 'b' => 'x y'], $seen->getCookieParams());
        self::assertSame('203.0.113.9', $seen->getServerParams()['REMOTE_ADDR'] ?? null);
    }

    /**
     * @return iterable<string, array{string, Uri, array<string, string|list<string>>, string, array<string, mixed>, array<string, string>}>
     */
    public static function requestLines(): iterable
    {
        yield 'a path alone' => ['GET', new Uri('http://example.com:8080/plaintext'), ['Host' => 'example.com:8080'], '/plaintext', [], []];
        yield 'a query and cookies' => [
            'GET',
            new Uri('http://example.com/search?q=a+b&tag%5B%5D=x&tag%5B%5D=y'),
            ['Host' => 'example.com', 'Cookie' => 'sid=abc'],
            '/search?q=a+b&tag%5B%5D=x&tag%5B%5D=y',
            ['q' => 'a b', 'tag' => ['x', 'y']],
            ['sid' => 'abc'],
        ];
        yield 'asterisk-form' => ['OPTIONS', new Uri('http://example.com'), ['Host' => 'example.com'], '', [], []];
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @param array<string, mixed> $query
     * @param array<string, string> $cookies
     */
    #[DataProvider('requestLines')]
    public function test_the_request_target_query_and_cookies_are_those_of_the_request_line(
        string $method,
        Uri $uri,
        array $headers,
        string $target,
        array $query,
        array $cookies,
    ): void {
        $seen = null;
        $before = time();

        self::adapter()->respond(new Request(new FakeClient(), $method, $uri, $headers), static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen = $request;

            return new Response(204);
        });

        self::assertInstanceOf(ServerRequestInterface::class, $seen);
        self::assertSame($target, $seen->getRequestTarget());
        self::assertSame($target, $seen->getServerParams()['REQUEST_URI'] ?? null);
        self::assertSame($query, $seen->getQueryParams());
        self::assertSame($cookies, $seen->getCookieParams());
        self::assertSame([], $seen->getAttributes());
        self::assertSame('1.1', $seen->getProtocolVersion());
        self::assertSame('', (string) $seen->getBody());

        $time = $seen->getServerParams()['REQUEST_TIME'] ?? null;
        $float = $seen->getServerParams()['REQUEST_TIME_FLOAT'] ?? null;
        self::assertIsInt($time);
        self::assertIsFloat($float);
        self::assertSame((int) $float, $time);
        self::assertGreaterThanOrEqual($before, $time);
    }

    public function test_a_forwarded_scheme_counts_only_from_a_trusted_peer(): void
    {
        $scheme = static function (string $peer, string $trusted): string {
            $seen = 'none';
            self::adapter(TrustedProxies::fromList($trusted === '' ? [] : [$trusted]))->respond(
                new Request(new FakeClient($peer), 'GET', new Uri('http://example.com/'), [
                    'Host' => 'example.com',
                    'X-Forwarded-Proto' => 'https',
                ]),
                static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                    $seen = $request->getUri()->getScheme();

                    return new Response(204);
                },
            );

            return $seen;
        };

        self::assertSame('https', $scheme('10.0.0.5', '10.0.0.0/8'));
        self::assertSame('http', $scheme('198.51.100.7', '10.0.0.0/8'));
    }

    public function test_each_request_gets_a_connection_that_reports_its_own_client(): void
    {
        $client = new FakeClient();
        $connection = null;

        self::adapter()->respond(
            new Request($client, 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']),
            static function (ServerRequestInterface $request, ClientConnectionInterface $given) use (&$connection): ResponseInterface {
                $connection = $given;

                return new Response(204);
            },
        );

        self::assertInstanceOf(ClientConnectionInterface::class, $connection);
        self::assertFalse($connection->isGone());
        $client->close();
        self::assertTrue($connection->isGone());
    }

    public function test_a_streamed_response_is_abandoned_and_refused_with_501(): void
    {
        $emitted = false;
        $app = new AppScope();
        $scope = new RequestScope($app);
        $streamed = new StreamedResponse(
            new Response(200),
            static function () use (&$emitted): void {
                $emitted = true;
            },
            new StreamScopeLease($app, $scope, 'GET', '/'),
        );

        $response = self::adapter()->respond(self::get(), static fn (): ResponseInterface => $streamed);

        self::assertTrue($scope->isDisposed(), 'the refusal settles the stream on this request');
        self::assertFalse($emitted);
        self::assertSame(501, $response->getStatus());
        self::assertSame(
            json_encode(['error' => RuntimeAdapterInterface::STREAMING_NOT_SUPPORTED_MESSAGE]),
            $response->getBody()->read(),
        );
    }

    public function test_a_handler_failure_is_a_500_that_names_nothing_from_it(): void
    {
        $response = self::adapter()->respond(self::get(), static function (): never {
            throw new RuntimeException('SENSITIVE_INTERNAL_DETAIL');
        });

        self::assertSame(500, $response->getStatus());
        self::assertStringNotContainsString('SENSITIVE', (string) $response->getBody()->read());
    }

    public function test_the_health_path_answers_without_the_handler(): void
    {
        $called = false;
        $response = self::adapter()->respond(
            new Request(new FakeClient(), 'GET', new Uri('http://example.com' . AmphpAdapter::HEALTH_PATH), ['Host' => 'example.com']),
            static function () use (&$called): ResponseInterface {
                $called = true;

                return new Response(200);
            },
        );

        self::assertSame(204, $response->getStatus());
        self::assertFalse($called);
    }

    public function test_the_response_keeps_status_reason_headers_cookies_and_body(): void
    {
        $response = self::adapter()->respond(self::get(), static fn (): ResponseInterface => (new Response(201, ['X-Multi' => ['a', 'b']], 'created', '1.1', 'Made'))
            ->withAddedHeader('Set-Cookie', 'a=1; Path=/; Expires=Wed, 09 Jun 2027 10:18:14 GMT')
            ->withAddedHeader('Set-Cookie', 'b=2'));

        self::assertSame(201, $response->getStatus());
        self::assertSame('Made', $response->getReason());
        self::assertSame(['a', 'b'], $response->getHeaderArray('x-multi'));
        self::assertSame(['a=1; Path=/; Expires=Wed, 09 Jun 2027 10:18:14 GMT', 'b=2'], $response->getHeaderArray('set-cookie'));
        self::assertSame('7', $response->getHeader('content-length'));
        self::assertSame('created', $response->getBody()->read());
        self::assertNull($response->getHeader('connection'));
    }

    public function test_a_response_without_its_own_reason_phrase_gets_the_status_default(): void
    {
        $missing = self::adapter()->respond(self::get(), static fn (): ResponseInterface => new Response(404));
        $unknown = self::adapter()->respond(self::get(), static fn (): ResponseInterface => new Response(299, reason: ''));

        self::assertSame('Not Found', $missing->getReason());
        self::assertSame(299, $unknown->getStatus());
        self::assertSame('', $unknown->getReason());
    }

    /**
     * A HEAD handler may declare the GET length over an empty body; that
     * length is what goes out, and a GET answer is measured from its body.
     */
    public function test_a_head_response_keeps_its_declared_content_length(): void
    {
        $sized = static fn (): ResponseInterface => new Response(200, ['Content-Length' => '11']);

        $head = self::adapter()->respond(new Request(new FakeClient(), 'HEAD', new Uri('http://example.com/'), ['Host' => 'example.com']), $sized);
        $get = self::adapter()->respond(self::get(), $sized);

        self::assertSame('11', $head->getHeader('content-length'));
        self::assertSame('0', $get->getHeader('content-length'));
    }

    public function test_a_response_sent_before_the_body_was_read_closes_the_connection(): void
    {
        $request = new Request(new FakeClient(), 'POST', new Uri('http://example.com/'), [
            'Host' => 'example.com',
            'Content-Length' => '7',
        ], 'payload');

        $unread = self::adapter()->respond($request, static fn (): ResponseInterface => new Response(413));
        $read = self::adapter()->respond(
            new Request(new FakeClient(), 'POST', new Uri('http://example.com/'), ['Host' => 'example.com', 'Content-Length' => '7'], 'payload'),
            static function (ServerRequestInterface $request): ResponseInterface {
                $request->getBody()->getContents();

                return new Response(200);
            },
        );

        self::assertSame('close', $unread->getHeader('connection'));
        self::assertNull($read->getHeader('connection'));
    }

    private static function get(): Request
    {
        return new Request(new FakeClient(), 'GET', new Uri('http://example.com/'), ['Host' => 'example.com']);
    }

    private static function adapter(?TrustedProxies $proxies = null): AmphpAdapter
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);

        return new AmphpAdapter(
            $proxies ?? TrustedProxies::fromList([]),
            new InheritedServerSocketFactory($socket),
            (string) stream_socket_get_name($socket, false),
            new ServerConfig(),
            static function (): void {},
        );
    }
}
