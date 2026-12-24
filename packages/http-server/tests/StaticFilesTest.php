<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use Amp\File\Driver\BlockingFilesystemDriver;
use Amp\File\FilesystemDriver;
use Closure;
use Kinetis\Config\Config;
use Kinetis\Http\TrustedProxies;
use Kinetis\HttpServer\Connection;
use Kinetis\HttpServer\Server;
use Kinetis\HttpServer\StaticFiles;
use Kinetis\HttpServer\StaticFileSettings;
use Kinetis\ProcessSupervisor\DispatchChannel;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;

use function Amp\File\createDefaultDriver;

/**
 * Static files over socket pairs in this process, with this test as the
 * client: which requests a file answers, the bytes that answer them, and
 * how the connection ends when the client or the file does not keep up.
 * The files are read through ext-eio when it is loaded, and through the
 * blocking driver otherwise.
 */
final class StaticFilesTest extends TestCase
{
    /** Seconds the test server lets unsent output go without a byte written. */
    private const float WRITE_TIMEOUT = 0.3;

    private const string CACHE_CONTROL = '/assets/=public, max-age=31536000, immutable;/assets/ext/=no-cache';

    private static ?FilesystemDriver $files = null;

    private string $base = '';

    private string $root = '';

    private ?Server $server = null;

    private ?Connection $connection = null;

    /** @var resource|null the supervisor's end of the dispatch channel */
    private $supervisor = null;

    /** @var list<resource> */
    private array $clients = [];

    /** @var list<string> method and path of each request the handler saw */
    private array $handled = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/kinetis-static-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/public';
        mkdir($this->root . '/assets/ext', recursive: true);
        mkdir($this->root . '/other');
        mkdir($this->root . '/.well-known');

        file_put_contents($this->base . '/secret.js', 'outside-secret');
        file_put_contents($this->base . '/outside.js', 'outside-linked');
        file_put_contents($this->root . '/assets/app.js', 'console.log(1);');
        file_put_contents($this->root . '/assets/ext/bundle.js', 'bundle');
        file_put_contents($this->root . '/assets/digits.txt', '0123456789');
        file_put_contents($this->root . '/assets/%2e%2e.js', 'literal-percent');
        file_put_contents($this->root . '/assets/a\\b.js', 'backslash');
        file_put_contents($this->root . '/other/a.txt', 'other');
        file_put_contents($this->root . '/index.php', '<?php echo "source";');
        file_put_contents($this->root . '/.env', 'SECRET=1');
        file_put_contents($this->root . '/.well-known/x.json', '{"well":"known"}');
        symlink($this->base . '/outside.js', $this->root . '/assets/linked.js');
        mkdir($this->root . '/assets/folder.js');
        posix_mkfifo($this->root . '/assets/pipe.js', 0600);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if (\is_resource($client)) {
                fclose($client);
            }
        }

        if (\is_resource($this->supervisor)) {
            fclose($this->supervisor);
        }

        self::delete($this->base);
    }

    /** @return iterable<string, array{string}> */
    public static function climbingPaths(): iterable
    {
        yield 'encoded slashes' => ['/assets/..%2f..%2fsecret.js'];
        yield 'encoded dots' => ['/assets/%2e%2e/%2e%2e/secret.js'];
        yield 'raw dots' => ['/assets/../../secret.js'];
        yield 'encoded slashes to /etc' => ['/assets/..%2f..%2f..%2f..%2f..%2f..%2fetc/passwd'];
        yield 'one encoded dot segment' => ['/assets/%2e%2e/x'];
    }

    #[DataProvider('climbingPaths')]
    public function test_a_path_that_climbs_out_of_the_root_reaches_the_application(string $target): void
    {
        $client = $this->connect();

        fwrite($client, "GET {$target} HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 1);

        self::assertSame(["GET {$target}"], $this->handled);
        self::assertSame('app', self::responses($wire)[0][2]);
        self::assertStringNotContainsString('outside-secret', $wire);
        self::assertStringNotContainsString('root:', $wire);
    }

    public function test_the_path_is_percent_decoded_exactly_once(): void
    {
        $client = $this->connect();

        fwrite($client, "GET /assets/%252e%252e.js HTTP/1.1\r\nHost: a\r\n\r\nGET /assets/%2e%2e.js HTTP/1.1\r\nHost: a\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 2));

        self::assertSame([200, 'literal-percent'], [$responses[0][0], $responses[0][2]]);
        self::assertSame([404, 'app'], [$responses[1][0], $responses[1][2]]);
        self::assertSame(['GET /assets/%2e%2e.js'], $this->handled);
    }

    public function test_a_php_file_in_the_root_reaches_the_application_and_its_source_never_leaves(): void
    {
        $client = $this->connect();

        fwrite($client, "GET /index.php HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 1);

        self::assertSame(['GET /index.php'], $this->handled);
        self::assertStringNotContainsString('source', $wire);
    }

    /** @return iterable<string, array{string}> */
    public static function doubtfulPaths(): iterable
    {
        yield 'dotfile' => ['/.env'];
        yield 'dot directory' => ['/.well-known/x.json'];
        yield 'trailing slash' => ['/assets/'];
        yield 'empty segment' => ['/assets//app.js'];
        yield 'NUL' => ['/assets/a%00.js'];
        yield 'backslash' => ['/assets/a%5Cb.js'];
        yield 'no extension' => ['/assets/app'];
        yield 'extension not served' => ['/assets/app.js.bak'];
        yield 'directory' => ['/assets'];
        yield 'missing file' => ['/assets/missing.js'];
        yield 'directory with an extension' => ['/assets/folder.js'];
        yield 'FIFO' => ['/assets/pipe.js'];
    }

    /**
     * Each falls through to the application, and the connection answers
     * the file request pipelined behind it.
     */
    #[DataProvider('doubtfulPaths')]
    public function test_a_doubtful_path_reaches_the_application_and_the_connection_stays_usable(string $target): void
    {
        $client = $this->connect();

        fwrite($client, "GET {$target} HTTP/1.1\r\nHost: a\r\n\r\nGET /assets/app.js HTTP/1.1\r\nHost: a\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 2));

        self::assertSame(["GET {$target}"], $this->handled);
        self::assertSame([404, 'app'], [$responses[0][0], $responses[0][2]]);
        self::assertSame([200, 'console.log(1);'], [$responses[1][0], $responses[1][2]]);
    }

    public function test_a_symlink_inside_the_root_is_followed_to_its_target(): void
    {
        $client = $this->connect();

        fwrite($client, "GET /assets/linked.js HTTP/1.1\r\nHost: a\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 1));

        self::assertSame([200, 'outside-linked'], [$responses[0][0], $responses[0][2]]);
        self::assertSame([], $this->handled);
    }

    public function test_a_file_is_sent_with_its_headers_and_the_longest_cache_control_prefix(): void
    {
        $client = $this->connect();
        $mtime = (int) filemtime($this->root . '/assets/app.js');

        fwrite($client, "GET /assets/app.js HTTP/1.1\r\nHost: a\r\n\r\nGET /assets/ext/bundle.js HTTP/1.1\r\nHost: a\r\n\r\nGET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 3));

        [$status, $headers, $body] = $responses[0];
        self::assertSame(200, $status);
        self::assertSame('console.log(1);', $body);
        self::assertSame('15', $headers['content-length']);
        self::assertSame('text/javascript; charset=utf-8', $headers['content-type']);
        self::assertSame('nosniff', $headers['x-content-type-options']);
        self::assertSame(gmdate('D, d M Y H:i:s', $mtime) . ' GMT', $headers['last-modified']);
        self::assertSame('W/"f-' . dechex($mtime) . '"', $headers['etag']);
        self::assertSame('bytes', $headers['accept-ranges']);
        self::assertSame('public, max-age=31536000, immutable', $headers['cache-control']);
        self::assertSame('keep-alive', $headers['connection']);

        self::assertSame([200, 'bundle', 'no-cache'], [$responses[1][0], $responses[1][2], $responses[1][1]['cache-control']]);

        self::assertSame([200, 'other', 'text/plain; charset=utf-8'], [$responses[2][0], $responses[2][2], $responses[2][1]['content-type']]);
        self::assertArrayNotHasKey('cache-control', $responses[2][1]);
        self::assertSame([], $this->handled);
    }

    public function test_head_sends_the_get_headers_without_a_body_and_the_next_request_follows(): void
    {
        $client = $this->connect();

        fwrite($client, "HEAD /assets/app.js HTTP/1.1\r\nHost: a\r\n\r\nGET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\nother"));

        [$head, $next] = explode("\r\n\r\n", $wire, 2);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $head);
        self::assertStringContainsString("Content-Length: 15\r\n", $head);
        self::assertStringContainsString("Content-Type: text/javascript; charset=utf-8\r\n", $head);
        self::assertStringContainsString("Accept-Ranges: bytes\r\n", $head);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $next, 'the HEAD response carried body bytes');
        self::assertSame([], $this->handled);
    }

    public function test_a_matching_entity_tag_is_a_304_without_a_body_or_a_length(): void
    {
        $client = $this->connect();
        $mtime = (int) filemtime($this->root . '/assets/app.js');
        $etag = 'W/"f-' . dechex($mtime) . '"';

        fwrite($client, "GET /assets/app.js HTTP/1.1\r\nHost: a\r\nIf-None-Match: \"x\", {$etag}\r\n\r\nGET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_ends_with($wire, "\r\n\r\nother"));

        [$head, $next] = explode("\r\n\r\n", $wire, 2);
        self::assertStringStartsWith('HTTP/1.1 304 Not Modified', $head);
        self::assertStringNotContainsString('Content-Length', $head);
        self::assertStringContainsString("ETag: {$etag}\r\n", $head);
        self::assertStringContainsString("Last-Modified: " . gmdate('D, d M Y H:i:s', $mtime) . " GMT\r\n", $head);
        self::assertStringContainsString("Cache-Control: public, max-age=31536000, immutable\r\n", $head);
        self::assertStringStartsWith('HTTP/1.1 200 OK', $next);
    }

    public function test_if_none_match_decides_over_if_modified_since(): void
    {
        $client = $this->connect();
        $modified = gmdate('D, d M Y H:i:s', (int) filemtime($this->root . '/assets/app.js')) . ' GMT';

        fwrite($client, "GET /assets/app.js HTTP/1.1\r\nHost: a\r\nIf-None-Match: \"other\"\r\nIf-Modified-Since: {$modified}\r\n\r\n"
            . "GET /assets/app.js HTTP/1.1\r\nHost: a\r\nIf-Modified-Since: {$modified}\r\n\r\n"
            . "GET /assets/app.js HTTP/1.1\r\nHost: a\r\nIf-None-Match: *\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => substr_count($wire, 'HTTP/1.1 304') === 2);

        self::assertStringStartsWith('HTTP/1.1 200 OK', $wire);
        self::assertStringContainsString("\r\n\r\nconsole.log(1);HTTP/1.1 304", $wire);
    }

    public function test_a_post_to_a_file_reaches_the_application(): void
    {
        $client = $this->connect();

        fwrite($client, "POST /assets/app.js HTTP/1.1\r\nHost: a\r\nContent-Length: 0\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 1));

        self::assertSame(['POST /assets/app.js'], $this->handled);
        self::assertSame('app', $responses[0][2]);
    }

    /**
     * @return iterable<string, array{list<string>, int, ?string, string}>
     *     the request's extra header lines, the status, the
     *     Content-Range and the body
     */
    public static function ranges(): iterable
    {
        $long = str_repeat('9', 25);

        yield 'first byte' => [['Range: bytes=0-0'], 206, 'bytes 0-0/10', '0'];
        yield 'suffix' => [['Range: bytes=-5'], 206, 'bytes 5-9/10', '56789'];
        yield 'open end' => [['Range: bytes=3-'], 206, 'bytes 3-9/10', '3456789'];
        yield 'last byte past the end' => [['Range: bytes=2-100'], 206, 'bytes 2-9/10', '23456789'];
        yield 'suffix past the start' => [['Range: bytes=-20'], 206, 'bytes 0-9/10', '0123456789'];
        yield '25-digit first byte' => [["Range: bytes={$long}-"], 416, 'bytes */10', ''];
        yield 'first byte at the end' => [['Range: bytes=10-'], 416, 'bytes */10', ''];
        yield 'last before first' => [['Range: bytes=5-3'], 416, 'bytes */10', ''];
        yield 'empty suffix' => [['Range: bytes=-0'], 416, 'bytes */10', ''];
        yield 'two ranges' => [['Range: bytes=0-0,2-2'], 200, null, '0123456789'];
        yield 'spaces' => [['Range: bytes = 0-1'], 200, null, '0123456789'];
        yield 'another unit' => [['Range: items=0-1'], 200, null, '0123456789'];
        yield 'stale If-Range date' => [['Range: bytes=0-0', 'If-Range: Thu, 01 Jan 1970 00:00:00 GMT'], 200, null, '0123456789'];
        yield 'If-Range entity tag' => [['Range: bytes=0-0', 'If-Range: W/"a-0"'], 200, null, '0123456789'];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('ranges')]
    public function test_a_range_request_is_answered_as_the_range_rules_say(array $lines, int $status, ?string $contentRange, string $body): void
    {
        $client = $this->connect();
        $extra = implode('', array_map(static fn (string $line): string => "{$line}\r\n", $lines));

        fwrite($client, "GET /assets/digits.txt HTTP/1.1\r\nHost: a\r\n{$extra}\r\nGET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 2));

        self::assertSame($status, $responses[0][0]);
        self::assertSame($contentRange, $responses[0][1]['content-range'] ?? null);
        self::assertSame((string) \strlen($body), $responses[0][1]['content-length']);
        self::assertSame($body, $responses[0][2]);
        self::assertSame([200, 'other'], [$responses[1][0], $responses[1][2]]);
    }

    public function test_a_matching_if_range_date_honours_the_range(): void
    {
        $client = $this->connect();
        $modified = gmdate('D, d M Y H:i:s', (int) filemtime($this->root . '/assets/digits.txt')) . ' GMT';

        fwrite($client, "GET /assets/digits.txt HTTP/1.1\r\nHost: a\r\nRange: bytes=1-2\r\nIf-Range: {$modified}\r\n\r\n");
        $responses = self::responses(self::readUntil($client, static fn (string $wire): bool => \count(self::responses($wire)) === 1));

        self::assertSame([206, 'bytes 1-2/10', '12'], [$responses[0][0], $responses[0][1]['content-range'], $responses[0][2]]);
    }

    public function test_head_and_a_satisfied_condition_ignore_the_range(): void
    {
        $client = $this->connect();
        $etag = 'W/"a-' . dechex((int) filemtime($this->root . '/assets/digits.txt')) . '"';

        fwrite($client, "HEAD /assets/digits.txt HTTP/1.1\r\nHost: a\r\nRange: bytes=0-0\r\n\r\n"
            . "GET /assets/digits.txt HTTP/1.1\r\nHost: a\r\nRange: bytes=0-0\r\nIf-None-Match: {$etag}\r\n\r\n");
        $wire = self::readUntil($client, static fn (string $wire): bool => str_contains($wire, 'HTTP/1.1 304'));

        self::assertStringStartsWith('HTTP/1.1 200 OK', $wire);
        self::assertStringContainsString("Content-Length: 10\r\n", $wire);
        self::assertStringNotContainsString('Content-Range', $wire);
    }

    /**
     * A client that stops reading a large file is closed once the write
     * timeout passes without progress, its file handle is closed with it,
     * and another connection is answered meanwhile.
     */
    public function test_a_client_that_stops_reading_a_file_is_closed_after_the_write_timeout(): void
    {
        file_put_contents($this->root . '/assets/large.txt', str_repeat('l', 64 * Connection::FILE_READ_BYTES));
        $stalled = $this->connect();
        $connection = $this->connection;
        $other = $this->connect();
        // The server ends of earlier tests' connections close first.
        self::wait(0.05);
        $descriptors = self::descriptors();

        fwrite($stalled, "GET /assets/large.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        self::wait(self::WRITE_TIMEOUT / 3);
        fwrite($other, "GET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        self::assertSame('other', self::responses(self::readUntil($other, static fn (string $wire): bool => \count(self::responses($wire)) === 1))[0][2]);
        self::assertFalse($connection?->isGone());

        self::wait(self::WRITE_TIMEOUT + 0.2);

        self::assertTrue($connection?->isGone(), 'a client that stopped reading still holds its connection');
        self::assertSame([], $this->handled);

        if ($descriptors !== null) {
            self::assertSame($descriptors - 1, self::descriptors(), 'the server end of the connection, and nothing more, was closed');
        }
    }

    /**
     * A file that shrinks while it is sent ends the connection after what
     * was read: the client sees fewer bytes than declared, then the end,
     * and never the response to the request pipelined behind it.
     */
    public function test_a_file_that_shrinks_while_it_is_sent_closes_the_connection(): void
    {
        $path = $this->root . '/assets/shrinking.txt';
        $size = 64 * Connection::FILE_READ_BYTES;
        file_put_contents($path, str_repeat('s', $size));
        $client = $this->connect();

        fwrite($client, "GET /assets/shrinking.txt HTTP/1.1\r\nHost: a\r\n\r\nGET /other/a.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        self::wait(0.05);
        $handle = fopen($path, 'r+');
        self::assertIsResource($handle);
        ftruncate($handle, 10);
        fclose($handle);

        $wire = self::readUntil($client, static fn (string $wire, bool $ended): bool => $ended, 10.0);
        [$head, $body] = explode("\r\n\r\n", $wire, 2);

        self::assertStringContainsString("Content-Length: {$size}\r\n", $head);
        self::assertGreaterThan(0, \strlen($body));
        self::assertLessThan($size, \strlen($body));
        self::assertSame(str_repeat('s', \strlen($body)), $body, 'bytes after the file were sent as its body');
        self::assertSame([], $this->handled);
    }

    /**
     * A client that leaves mid-file ends the request: its Fiber returns,
     * the connection is forgotten, and a drain finds nothing to wait for.
     */
    public function test_a_client_that_leaves_mid_file_is_forgotten_and_the_drain_completes(): void
    {
        file_put_contents($this->root . '/assets/large.txt', str_repeat('l', 64 * Connection::FILE_READ_BYTES));
        $client = $this->connect();
        $connection = $this->connection;

        fwrite($client, "GET /assets/large.txt HTTP/1.1\r\nHost: a\r\n\r\n");
        self::readUntil($client, static fn (string $wire): bool => \strlen($wire) > Connection::FILE_READ_BYTES);
        fclose($client);
        self::wait(0.1);

        self::assertTrue($connection?->isGone());
        self::assertSame([], (new \ReflectionProperty(Server::class, 'connections'))->getValue($this->server));

        $started = microtime(true);
        self::assertTrue($this->server?->stop(2.0));
        self::assertLessThan(0.5, microtime(true) - $started);
    }

    /**
     * @return resource the client's end of a new connection
     */
    private function connect()
    {
        if ($this->server === null) {
            [$this->supervisor, $channel] = self::pair();
            $handled = &$this->handled;
            $settings = StaticFileSettings::fromConfig(new Config([
                'APP_STATIC_ROOT' => 'public',
                'APP_STATIC_CACHE_CONTROL' => self::CACHE_CONTROL,
            ]), $this->base);
            self::assertNotNull($settings);

            $this->server = new Server(
                static function (ServerRequestInterface $request) use (&$handled): ResponseInterface {
                    $handled[] = $request->getMethod() . ' ' . $request->getRequestTarget();

                    return new Response(404, [], 'app');
                },
                1_024,
                TrustedProxies::fromList([]),
                new DispatchChannel($channel, static function (): void {}),
                100,
                1.0,
                self::WRITE_TIMEOUT,
                new StaticFiles($settings, self::files()),
            );
        }

        [$server, $client] = self::pair();
        stream_set_blocking($server, false);
        stream_set_read_buffer($server, 0);
        stream_set_write_buffer($server, 0);
        $this->connection = new Connection($this->server, $server);
        stream_set_blocking($client, false);
        $this->clients[] = $client;

        return $client;
    }

    private static function files(): FilesystemDriver
    {
        return self::$files ??= \extension_loaded('eio') ? createDefaultDriver() : new BlockingFilesystemDriver();
    }

    /**
     * The complete responses at the start of $wire, each framed by its
     * `Content-Length`.
     *
     * @return list<array{int, array<string, string>, string}> status,
     *     headers by lower-case name, body
     */
    private static function responses(string $wire): array
    {
        $responses = [];

        while (($end = strpos($wire, "\r\n\r\n")) !== false) {
            $lines = explode("\r\n", substr($wire, 0, $end));
            $status = (int) substr((string) array_shift($lines), 9, 3);
            $headers = [];

            foreach ($lines as $line) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }

            $length = (int) ($headers['content-length'] ?? 0);

            if (\strlen($wire) < $end + 4 + $length) {
                break;
            }

            $responses[] = [$status, $headers, substr($wire, $end + 4, $length)];
            $wire = substr($wire, $end + 4 + $length);
        }

        return $responses;
    }

    /** The descriptors this process holds open, where /proc lists them. */
    private static function descriptors(): ?int
    {
        $entries = is_dir('/proc/self/fd') ? scandir('/proc/self/fd') : false;

        return $entries === false ? null : \count($entries);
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

    /**
     * Runs the loop until what $client has received satisfies $done.
     *
     * @param resource $client
     * @param Closure(string, bool): bool $done given the bytes so far and whether the server closed
     */
    private static function readUntil($client, Closure $done, float $timeout = 2.0): string
    {
        $wire = '';
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            self::wait(0.005);
            $wire .= (string) fread($client, 1_048_576);
            $ended = feof($client);

            if ($done($wire, $ended)) {
                return $wire;
            }

            if ($ended) {
                break;
            }
        }

        self::fail("The expected response did not arrive:\n" . substr($wire, 0, 2_000));
    }

    private static function wait(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $suspension->resume());
        $suspension->suspend();
    }

    private static function delete(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = "{$path}/{$entry}";
            is_dir($child) && !is_link($child) ? self::delete($child) : unlink($child);
        }

        rmdir($path);
    }
}
