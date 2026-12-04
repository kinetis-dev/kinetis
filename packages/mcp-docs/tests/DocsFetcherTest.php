<?php

declare(strict_types=1);

namespace Kinetis\McpDocs\Tests;

use Closure;
use Kinetis\McpDocs\DocsCache;
use Kinetis\McpDocs\DocsDocument;
use Kinetis\McpDocs\DocsFetcher;
use Kinetis\McpDocs\DocsSource;
use Kinetis\McpDocs\Exception\DocsFetchException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DocsFetcherTest extends TestCase
{
    private const string TAG_URL
        = 'https://raw.githubusercontent.com/kinetis-dev/kinetis/refs/tags/queue/v1.4.2/docs/queue.md';
    private const string MAIN_URL
        = 'https://raw.githubusercontent.com/kinetis-dev/kinetis/refs/heads/main/docs/queue.md';

    private string $cache;

    /** @var list<string> */
    private array $requested = [];

    /** @var array<string, list<MockResponse|Closure(): MockResponse>> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/kinetis-mcp-docs-test-' . bin2hex(random_bytes(6));
    }

    public function test_an_installed_release_is_served_from_its_monorepo_tag(): void
    {
        $this->respond(self::TAG_URL, new MockResponse('# Queue 1.4.2'));

        $document = $this->fetch('1.4.2');

        self::assertSame('# Queue 1.4.2', $document->text);
        self::assertSame('queue/v1.4.2', $document->ref);
        self::assertSame([], $document->warnings);
        self::assertSame([self::TAG_URL], $this->requested);
    }

    public function test_a_v_prefixed_release_resolves_to_the_same_tag(): void
    {
        $this->respond(self::TAG_URL, new MockResponse('# Queue'));

        self::assertSame('queue/v1.4.2', $this->fetch('v1.4.2')->ref);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function unreleasedProvider(): iterable
    {
        yield 'not installed' => [null, 'kinetis/queue is not installed in this project; serving main.'];
        yield 'a branch' => ['dev-main', 'kinetis/queue is installed at dev-main, which is not a release; serving main.'];
        yield 'a pre-release' => ['1.5.0-beta1', 'kinetis/queue is installed at 1.5.0-beta1, which is not a release; serving main.'];
    }

    #[DataProvider('unreleasedProvider')]
    public function test_a_package_without_a_stable_installed_release_is_served_from_main(
        ?string $version,
        string $warning,
    ): void {
        $this->respond(self::MAIN_URL, new MockResponse('# Queue main'));

        $document = $this->fetch($version);

        self::assertSame('main', $document->ref);
        self::assertSame('# Queue main', $document->text);
        self::assertSame([$warning], $document->warnings);
        self::assertSame([self::MAIN_URL], $this->requested);
    }

    public function test_a_tag_without_the_page_falls_back_to_main_with_a_warning(): void
    {
        $this->respond(self::TAG_URL, new MockResponse('', ['http_code' => 404]));
        $this->respond(self::MAIN_URL, new MockResponse('# Queue main'));

        $document = $this->fetch('1.4.2');

        self::assertSame('main', $document->ref);
        self::assertSame(
            ['docs/queue.md is not published at queue/v1.4.2 on kinetis-dev/kinetis; serving main.'],
            $document->warnings,
        );
        self::assertSame([self::TAG_URL, self::MAIN_URL], $this->requested);
    }

    public function test_tag_content_is_never_fetched_again(): void
    {
        $this->respond(self::TAG_URL, new MockResponse('# Queue 1.4.2'));
        $this->fetch('1.4.2');
        $this->age(self::TAG_URL, 30 * 24 * 3600);

        self::assertSame('# Queue 1.4.2', $this->fetch('1.4.2')->text);
        self::assertSame([self::TAG_URL], $this->requested);
    }

    public function test_main_is_served_from_the_cache_within_its_ttl_and_fetched_again_after(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('first'));
        $this->respond(self::MAIN_URL, new MockResponse('second'));

        $this->fetch(null);
        $this->age(self::MAIN_URL, DocsFetcher::MAIN_TTL_SECONDS - 60);
        self::assertSame('first', $this->fetch(null)->text);
        self::assertCount(1, $this->requested);

        $this->age(self::MAIN_URL, DocsFetcher::MAIN_TTL_SECONDS + 1);
        self::assertSame('second', $this->fetch(null)->text);
        self::assertCount(2, $this->requested);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function refusingStatusProvider(): iterable
    {
        yield 'rate limited' => [429];
        yield 'a server failure' => [503];
    }

    #[DataProvider('refusingStatusProvider')]
    public function test_a_throttling_or_failing_origin_serves_the_stale_copy_with_a_note(int $status): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('cached'));
        $this->respond(self::MAIN_URL, new MockResponse('', ['http_code' => $status]));
        $this->fetch(null);
        $this->age(self::MAIN_URL, 3600);

        $document = $this->fetch(null);

        self::assertSame('cached', $document->text);
        self::assertSame('main', $document->ref);
        self::assertStringContainsString("The origin answered {$status} for " . self::MAIN_URL, $document->warnings[1]);
        self::assertStringContainsString('serving the copy cached', $document->warnings[1]);
    }

    public function test_an_unreachable_origin_serves_the_stale_copy_with_a_note(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('cached'));
        $this->fetch(null);
        $this->age(self::MAIN_URL, 3600);
        $this->respond(self::MAIN_URL, static fn (): never => throw new TransportException('name resolution failed'));

        $document = $this->fetch(null);

        self::assertSame('cached', $document->text);
        self::assertStringContainsString('name resolution failed', $document->warnings[1]);
    }

    public function test_a_throttled_fetch_with_nothing_cached_carries_retry_after(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('', [
            'http_code' => 429,
            'response_headers' => ['Retry-After' => '120'],
        ]));

        $this->expectException(DocsFetchException::class);
        $this->expectExceptionMessage('the origin answered 429 and no cached copy exists. Retry-After: 120.');

        $this->fetch(null);
    }

    public function test_a_server_failure_with_nothing_cached_fails_without_retry_after(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('', ['http_code' => 502]));

        $this->expectException(DocsFetchException::class);
        $this->expectExceptionMessage('the origin answered 502 and no cached copy exists.');

        $this->fetch(null);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function failingStatusProvider(): iterable
    {
        yield 'a redirect that is never followed' => [302, 'expected status 200, got 302'];
        yield 'missing on main' => [404, 'the file does not exist (404)'];
        yield 'forbidden' => [403, 'expected status 200, got 403'];
    }

    #[DataProvider('failingStatusProvider')]
    public function test_any_other_status_fails_naming_it(int $status, string $message): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('body', ['http_code' => $status]));

        $this->expectException(DocsFetchException::class);
        $this->expectExceptionMessage($message);

        $this->fetch(null);
    }

    public function test_a_transport_failure_with_nothing_cached_is_reported_with_its_own_reason(): void
    {
        $this->respond(self::MAIN_URL, static fn (): never => throw new TransportException('name resolution failed'));

        $this->expectException(DocsFetchException::class);
        $this->expectExceptionMessage('name resolution failed');

        $this->fetch(null);
    }

    public function test_the_request_follows_no_redirect_and_carries_both_deadlines(): void
    {
        $response = new MockResponse('body');
        $this->respond(self::MAIN_URL, $response);
        $this->fetch(null);

        $options = $response->getRequestOptions();

        self::assertSame('GET', $response->getRequestMethod());
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(10.0, $options['timeout']);
        self::assertSame(30.0, $options['max_duration']);
    }

    public function test_a_body_past_the_size_cap_is_abandoned(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse([
            str_repeat('a', 3 * 1024 * 1024),
            str_repeat('b', 2 * 1024 * 1024),
        ]));

        $this->expectException(DocsFetchException::class);
        $this->expectExceptionMessage('exceeds the 4194304-byte cap');

        $this->fetch(null);
    }

    public function test_a_body_at_the_size_cap_is_returned(): void
    {
        $body = str_repeat('a', 4 * 1024 * 1024);
        $this->respond(self::MAIN_URL, new MockResponse([$body]));

        self::assertSame($body, $this->fetch(null)->text);
    }

    public function test_a_body_that_is_not_utf8_is_refused_and_not_cached(): void
    {
        $this->respond(self::TAG_URL, new MockResponse("\xC3\x28"));

        try {
            $this->fetch('1.4.2');
            self::fail('A body that is not UTF-8 was served.');
        } catch (DocsFetchException $e) {
            self::assertStringContainsString('not valid UTF-8', $e->getMessage());
        }

        self::assertNull(new DocsCache($this->cache)->read(self::TAG_URL));
    }

    public function test_a_failed_cache_write_leaves_no_partial_file_and_serves_the_page(): void
    {
        $this->respond(self::MAIN_URL, new MockResponse('page'));
        // The entry's own path is a directory, so the rename into place fails.
        mkdir($this->cache . '/' . hash('sha256', self::MAIN_URL) . '.md', 0o755, true);

        $document = $this->fetch(null);

        self::assertSame('page', $document->text);
        self::assertSame('Could not cache ' . self::MAIN_URL . '.', $document->warnings[1]);
        self::assertSame([hash('sha256', self::MAIN_URL) . '.md'], array_values(array_diff(
            (array) scandir($this->cache),
            ['.', '..'],
        )));
    }

    public function test_a_cache_write_replaces_the_entry_whole(): void
    {
        $cache = new DocsCache($this->cache);

        self::assertTrue($cache->write(self::MAIN_URL, 'first'));
        self::assertTrue($cache->write(self::MAIN_URL, 'second'));

        self::assertSame('second', $cache->read(self::MAIN_URL)['text'] ?? null);
        self::assertCount(1, (array) glob($this->cache . '/*'));
    }

    public function test_the_standalone_cache_follows_xdg_then_home(): void
    {
        $xdg = getenv('XDG_CACHE_HOME');
        $home = getenv('HOME');

        try {
            putenv('XDG_CACHE_HOME=/xdg');
            self::assertSame('/xdg/kinetis/mcp-docs', DocsCache::defaultDirectory());

            putenv('XDG_CACHE_HOME');
            putenv('HOME=/home/someone');
            self::assertSame('/home/someone/.cache/kinetis/mcp-docs', DocsCache::defaultDirectory());
        } finally {
            putenv($xdg === false ? 'XDG_CACHE_HOME' : "XDG_CACHE_HOME={$xdg}");
            putenv($home === false ? 'HOME' : "HOME={$home}");
        }
    }

    public function test_the_default_client_and_version_source_are_built_when_none_is_given(): void
    {
        // Constructing it is the whole assertion: no request is made, so
        // nothing here reaches the network.
        self::assertInstanceOf(DocsFetcher::class, new DocsFetcher($this->cache));
    }

    /**
     * Queues one response for $url; requests are answered in order and
     * every requested URL is recorded.
     *
     * @param MockResponse|Closure(): MockResponse $response
     */
    private function respond(string $url, MockResponse|Closure $response): void
    {
        $this->responses[$url][] = $response;
    }

    private function fetch(?string $installed): DocsDocument
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requested[] = $url;
            $response = array_shift($this->responses[$url]);
            self::assertNotNull($response, "Unexpected request to {$url}.");

            return $response instanceof Closure ? $response() : $response;
        });

        $fetcher = new DocsFetcher($this->cache, $client, static fn (string $package): ?string
            => $package === 'kinetis/queue' ? $installed : null);

        return $fetcher->fetch(DocsSource::kinetis(), 'queue.md', 'kinetis/queue');
    }

    /** Makes the cached copy of $url $seconds old. */
    private function age(string $url, int $seconds): void
    {
        touch($this->cache . '/' . hash('sha256', $url) . '.md', time() - $seconds);
        clearstatcache();
    }
}
