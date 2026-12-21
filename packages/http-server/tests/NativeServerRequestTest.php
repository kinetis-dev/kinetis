<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use InvalidArgumentException;
use Kinetis\Http\MediaType;
use Kinetis\Http\StringStream;
use Kinetis\Http\TrustedProxies;
use Kinetis\HttpServer\Connection;
use Kinetis\HttpServer\NativeServerRequest;
use Kinetis\HttpServer\ParsedHead;
use Kinetis\HttpServer\RequestParser;
use Kinetis\HttpServer\Server;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class NativeServerRequestTest extends TestCase
{
    /** @var list<resource> */
    private array $streams = [];

    private ?Connection $connection = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection?->close();

        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function test_the_uri_is_built_on_first_use_and_reads_back_the_request(): void
    {
        $origin = $this->request("GET /a/b?c=d HTTP/1.1\r\nHost: Example.com:8080\r\n\r\n");
        self::assertNull(self::property($origin, 'uri'), 'no URI before one is asked for');

        $origin->getMethod();
        $origin->getHeaders();
        $origin->withAttribute('a', 1)->getAttributes();
        self::assertNull(self::property($origin, 'uri'), 'reading the request builds no URI');

        self::assertSame('http://example.com:8080/a/b?c=d', (string) $origin->getUri());
        self::assertSame($origin->getUri(), $origin->getUri());
        self::assertSame('http://other.example:81/p', (string) $this->request("GET http://other.example:81/p HTTP/1.1\r\nHost: a\r\n\r\n")->getUri());
        self::assertSame('http:/p?q', (string) $this->request("GET /p?q HTTP/1.0\r\n\r\n")->getUri());
    }

    /**
     * What RequestBodyMiddleware and the form parser apply to a request
     * with a body clones this view, and the Nyholm request a later header
     * change builds carries every one of them.
     */
    public function test_body_parsed_body_and_files_change_this_view_and_reach_the_delegate(): void
    {
        $request = $this->request("POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3\r\n\r\nabc");
        $staged = new StringStream('xyz');

        $changed = $request->withBody($staged)->withParsedBody(['a' => '1'])->withUploadedFiles(['f' => 'file'])->withAttribute('k', 'v');

        self::assertNull(self::property($changed, 'delegate'));
        self::assertSame('abc', (string) $request->getBody());
        self::assertNull($request->getParsedBody());
        self::assertSame([], $request->getUploadedFiles());
        self::assertSame($staged, $changed->getBody());
        self::assertSame(['a' => '1'], $changed->getParsedBody());
        self::assertSame(['f' => 'file'], $changed->getUploadedFiles());

        $delegated = $changed->withHeader('X-A', '1');

        self::assertNotNull(self::property($delegated, 'delegate'));
        self::assertSame($staged, $delegated->getBody());
        self::assertSame(['a' => '1'], $delegated->getParsedBody());
        self::assertSame(['f' => 'file'], $delegated->getUploadedFiles());
        self::assertSame('v', $delegated->getAttribute('k'));
        self::assertSame(['1'], $delegated->getHeader('x-a'));
        self::assertSame('/', $delegated->getRequestTarget());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authorities(): iterable
    {
        foreach ([
            'a', 'a:', 'a:8080', 'a:00080', 'a:65535', 'a:65536', 'a:99999', 'a:000080', 'a:1000000',
            '[::1]', '[::ffff]', '[1:2:3:4:5:6:7:8]', '[::1]:', '[::1]:443', '[::1]:65535', '[::1]:65536', '[::1]:000001',
        ] as $authority) {
            yield $authority => [$authority];
        }
    }

    /**
     * A request is refused before it is built exactly when the URI it
     * names could not be built.
     */
    #[DataProvider('authorities')]
    public function test_an_authority_is_refused_exactly_when_no_uri_can_hold_it(string $authority): void
    {
        try {
            new Uri('http://' . $authority . '/');
            $holdable = true;
        } catch (InvalidArgumentException) {
            $holdable = false;
        }

        try {
            $this->request("GET / HTTP/1.1\r\nHost: {$authority}\r\n\r\n");
            $accepted = true;
        } catch (InvalidArgumentException) {
            $accepted = false;
        }

        self::assertSame($holdable, $accepted);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function targets(): iterable
    {
        yield 'an origin-form path' => ["GET /a/b?c=d HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'the root' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'escapes' => ["GET /a%20b/%C3%A9 HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'sub-delims, colon and at' => ["GET /!\$&'()*+,;=:@~-._ HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'the asterisk form' => ["OPTIONS * HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'a CONNECT authority' => ["CONNECT a:443 HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'the absolute form' => ["GET http://b:81/p/q?r HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'the absolute form without a path' => ["GET http://b?r HTTP/1.1\r\nHost: a\r\n\r\n", false];
        yield 'no authority' => ["GET /p?q HTTP/1.0\r\n\r\n", false];
        yield 'leading slashes' => ["GET //a//b HTTP/1.1\r\nHost: a\r\n\r\n", true];
        yield 'leading slashes without an authority' => ["GET //a HTTP/1.0\r\n\r\n", true];
        yield 'a fragment' => ["GET /a#b HTTP/1.1\r\nHost: a\r\n\r\n", true];
        yield 'a stray percent' => ["GET /a%2/%zz HTTP/1.1\r\nHost: a\r\n\r\n", true];
        yield 'bytes the URI escapes' => ["GET /a\"<>[]{}|\\^` HTTP/1.1\r\nHost: a\r\n\r\n", true];
    }

    /**
     * uriPath() answers what getUri()->getPath() answers, from the parsed
     * path where the URI would read it back unchanged and from the URI
     * otherwise; getUri() still answers the same URI afterwards.
     */
    #[DataProvider('targets')]
    public function test_the_uri_path_is_the_path_the_uri_reads_back(string $raw, bool $buildsUri): void
    {
        $built = $this->request($raw)->getUri();
        $expected = $built->getPath();
        $request = $this->request($raw);

        self::assertSame($expected, $request->uriPath());
        self::assertSame($buildsUri, self::property($request, 'uri') !== null);
        self::assertSame((string) $built, (string) $request->getUri());
        self::assertSame($expected, $request->getUri()->getPath());
        self::assertSame($expected, $request->withHeader('X-A', '1')->uriPath());
    }

    /**
     * Every path of up to six bytes drawn from what a request target may
     * hold, read both ways.
     */
    public function test_the_uri_path_agrees_with_the_uri_for_every_target_byte(): void
    {
        $bytes = array_map(chr(...), range(0x21, 0x7E));
        $this->request("GET / HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertNotNull($this->connection);
        mt_srand(1);

        for ($i = 0; $i < 3_000; $i++) {
            $path = '/';

            for ($n = mt_rand(0, 5); $n > 0; $n--) {
                $path .= $bytes[mt_rand(0, \count($bytes) - 1)];
            }

            if (str_contains($path, '?')) {
                continue;
            }

            $parsed = RequestParser::parse("GET {$path} HTTP/1.1\r\nHost: a\r\n\r\n", 0);
            self::assertIsArray($parsed, $path);
            self::assertInstanceOf(ParsedHead::class, $parsed[0]);
            $built = new NativeServerRequest($parsed[0], '', $this->connection, 'http', 0.0);
            $read = new NativeServerRequest($parsed[0], '', $this->connection, 'http', 0.0);

            self::assertSame($built->getUri()->getPath(), $read->uriPath(), $path);
        }
    }

    public function test_a_parsed_body_that_is_neither_array_object_nor_null_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->request("GET / HTTP/1.1\r\nHost: a\r\n\r\n")->withParsedBody('text');
    }

    /**
     * @return iterable<string, array{string, \Closure(ServerRequestInterface): ServerRequestInterface, bool}>
     */
    public static function bodies(): iterable
    {
        $same = static fn (ServerRequestInterface $request): ServerRequestInterface => $request;

        yield 'a GET' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", $same, true];
        yield 'a zero length' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 0\r\n\r\n", $same, true];
        yield 'a zero length padded with zeros' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 00\r\n\r\n", $same, false];
        yield 'a length' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3\r\n\r\nabc", $same, false];
        yield 'a chunked body' => ["POST / HTTP/1.1\r\nHost: a\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n", $same, false];
        yield 'a content type' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Type: text/plain\r\n\r\n", $same, false];
        yield 'an empty form' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Type: application/x-www-form-urlencoded\r\n\r\n", $same, false];
        yield 'an attribute added' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withAttribute('a', 1), true];
        yield 'an empty body staged' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withBody(new StringStream('')), true];
        yield 'a body put on a GET' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withBody(new StringStream('x')), false];
        yield 'a non-seekable empty body' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withBody(Stream::create(self::closedPipe())), false];
        yield 'a header added' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withHeader('X-A', '1'), false];
        yield 'a content type added' => ["GET / HTTP/1.1\r\nHost: a\r\n\r\n", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withAddedHeader('Content-Type', 'application/x-www-form-urlencoded'), false];
        yield 'a header removed' => ["POST / HTTP/1.1\r\nHost: a\r\nContent-Length: 3\r\n\r\nabc", static fn (ServerRequestInterface $r): ServerRequestInterface => $r->withoutHeader('Content-Length'), false];
    }

    /**
     * isBodyless() answers true only where RequestBodyMiddleware's own
     * generic check would find the request known empty, for this view
     * and every clone a with*() call makes of it.
     *
     * @param \Closure(ServerRequestInterface): ServerRequestInterface $change
     */
    #[DataProvider('bodies')]
    public function test_bodyless_holds_only_where_the_generic_check_finds_the_request_empty(string $raw, \Closure $change, bool $bodyless): void
    {
        $request = $change($this->request($raw));
        self::assertInstanceOf(NativeServerRequest::class, $request);

        self::assertSame($bodyless, $request->isBodyless());

        if ($bodyless) {
            $body = $request->getBody();
            $declared = $request->getHeaderLine('Content-Length');

            self::assertFalse($request->hasHeader('Transfer-Encoding'));
            self::assertSame(0, ctype_digit($declared) ? (int) $declared : 0);
            self::assertSame(0, $body->getSize());
            self::assertTrue($body->isSeekable());
            self::assertFalse(MediaType::isFormEncoded($request->getHeaderLine('Content-Type')));
        }
    }

    private function request(string $raw): NativeServerRequest
    {
        $parsed = RequestParser::parse($raw, 1_024);
        self::assertIsArray($parsed);
        [$head, $body] = $parsed;
        self::assertInstanceOf(ParsedHead::class, $head);

        [$channel, $supervisor] = self::pair();
        [$server, $client] = self::pair();
        array_push($this->streams, $supervisor, $client);
        $this->connection?->close();
        $owner = new Server(static fn (): ResponseInterface => new Response(), 1_024, TrustedProxies::fromList([]), new DispatchChannel($channel, static function (): void {}), 1, 75.0, 30.0);
        $this->connection = new Connection($owner, $server);

        $request = $owner->request($this->connection, $head, $body);
        self::assertInstanceOf(NativeServerRequest::class, $request);

        return $request;
    }

    private static function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    /**
     * @return resource
     */
    private static function closedPipe()
    {
        [$read, $write] = self::pair();
        fclose($write);

        return $read;
    }

    /**
     * @return array{resource, resource}
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        return $pair;
    }
}
