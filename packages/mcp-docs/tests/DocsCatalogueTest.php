<?php

declare(strict_types=1);

namespace Kinetis\McpDocs\Tests;

use JsonException;
use Kinetis\McpDocs\DocsApplication;
use Kinetis\McpDocs\DocsCatalogue;
use Kinetis\McpDocs\DocsFetcher;
use Kinetis\McpDocs\DocsPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Reading each source's published catalogue. Some tests read the
 * monorepo the package lives in — its own `docs/_extra/catalogue.json`
 * and manifest. The `tests/` directory is export-ignored, so they never
 * travel to the split repository.
 */
final class DocsCatalogueTest extends TestCase
{
    private const string MONOREPO_ROOT = __DIR__ . '/../../..';
    private const string RAW = 'https://raw.githubusercontent.com/';
    private const string KINETIS_MAIN = self::RAW . 'kinetis-dev/kinetis/refs/heads/main/docs/_extra/catalogue.json';
    private const string VECTOR_MAIN = self::RAW . 'kinetis-dev/vector-dev/refs/heads/main/docs/_extra/catalogue.json';

    /** @var list<string> */
    private array $requested = [];

    public function test_each_catalogue_is_read_at_its_owner_packages_release(): void
    {
        $loaded = $this->load([
            self::RAW . 'kinetis-dev/kinetis/refs/tags/framework/v1.5.3/docs/_extra/catalogue.json'
                => self::catalogue([['index.md', 'kinetis/framework']]),
            self::RAW . 'kinetis-dev/vector-dev/refs/tags/vector/v2.0.1/docs/_extra/catalogue.json'
                => self::catalogue([['resources/fields.md', 'kinetis/vector']]),
        ], ['kinetis/framework' => '1.5.3', 'kinetis/vector' => '2.0.1']);

        self::assertSame(['kinetis://docs/index', 'kinetis://vector/resources/fields'], self::uris($loaded['pages']));
        self::assertSame('resources/fields.md', $loaded['pages'][1]->path);
        self::assertSame('kinetis/vector', $loaded['pages'][1]->package);
        self::assertSame([], $loaded['warnings']);
    }

    public function test_an_unreleased_owner_reads_the_catalogue_from_main_with_a_warning(): void
    {
        $loaded = $this->load([
            self::KINETIS_MAIN => self::catalogue([['index.md', 'kinetis/framework']]),
            self::VECTOR_MAIN => self::catalogue([['index.md', 'kinetis/vector']]),
        ], ['kinetis/framework' => 'dev-main']);

        self::assertSame(['kinetis://docs/index', 'kinetis://vector/index'], self::uris($loaded['pages']));
        self::assertContains(
            'kinetis-dev/kinetis catalogue: kinetis/framework is installed at dev-main, which is not a release; '
            . 'serving main.',
            $loaded['warnings'],
        );
    }

    public function test_a_source_without_a_catalogue_contributes_no_pages_and_says_why(): void
    {
        $loaded = $this->load([self::KINETIS_MAIN => self::catalogue([['index.md', 'kinetis/framework']])], []);

        self::assertSame(['kinetis://docs/index'], self::uris($loaded['pages']));
        self::assertStringStartsWith('kinetis-dev/vector-dev contributes no pages: Could not fetch', end($loaded['warnings']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCatalogueProvider(): iterable
    {
        yield 'not JSON' => ['{'];
        yield 'another version' => ['{"version":2,"pages":[]}'];
    }

    #[DataProvider('malformedCatalogueProvider')]
    public function test_a_malformed_catalogue_contributes_no_pages(string $body): void
    {
        $loaded = $this->load([self::KINETIS_MAIN => $body], []);

        self::assertSame([], $loaded['pages']);
        self::assertCount(1, array_filter(
            $loaded['warnings'],
            static fn (string $warning): bool => str_starts_with($warning, 'kinetis-dev/kinetis contributes no pages'),
        ));
    }

    /**
     * A path from a remote catalogue ends up in a URL, so an entry that
     * could step outside `docs/` is skipped, not served.
     */
    public function test_an_entry_without_the_published_shape_is_skipped(): void
    {
        $loaded = $this->load([
            self::KINETIS_MAIN => self::catalogue([
                ['index.md', 'kinetis/framework'],
                ['../../README.md', 'kinetis/framework'],
                ['queue.md', 'not a package'],
            ]),
        ], []);

        self::assertSame(['kinetis://docs/index'], self::uris($loaded['pages']));
        self::assertCount(2, array_filter(
            $loaded['warnings'],
            static fn (string $warning): bool => str_contains($warning, 'skipped an entry'),
        ));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function agentGuideProvider(): iterable
    {
        yield 'agent-workflow' => ['agent-workflow', 'Agent Workflow', 'installed-version'];
        yield 'application-recipes' => ['application-recipes', 'Application Recipes', 'recipes'];
        yield 'agent-correctness' => ['agent-correctness', 'Agent Correctness Review', 'checklist'];
        yield 'orbitron' => ['orbitron', 'Orbitron', 'kinetis/orbitron'];
        yield 'appendix-orbitron' => ['appendix-orbitron', 'Appendix: Orbitron', 'trust boundary'];
        yield 'vector' => ['vector', 'Vector', 'optional'];
    }

    /**
     * The monorepo's own published catalogue, read the way a client
     * reads it: the agent guides and harness pages are catalogued with
     * task-oriented names.
     */
    #[DataProvider('agentGuideProvider')]
    public function test_the_published_catalogue_carries_the_agent_guides(
        string $slug,
        string $expectedName,
        string $descriptionNeedle,
    ): void {
        $published = (string) file_get_contents(self::MONOREPO_ROOT . '/docs/_extra/catalogue.json');
        $loaded = $this->load([self::KINETIS_MAIN => $published], []);

        $pages = array_values(array_filter(
            $loaded['pages'],
            static fn (DocsPage $page): bool => $page->uri() === "kinetis://docs/{$slug}",
        ));

        self::assertCount(1, $pages);
        self::assertSame($expectedName, $pages[0]->name);
        self::assertStringContainsStringIgnoringCase($descriptionNeedle, $pages[0]->description);
    }

    /**
     * The version a client is told in `initialize` is the version this
     * package publishes.
     *
     * @throws JsonException
     */
    public function test_the_advertised_server_version_matches_the_manifest(): void
    {
        $manifestPath = self::MONOREPO_ROOT . '/packages.manifest.json';

        self::assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($manifest);
        self::assertSame($manifest['packages']['mcp-docs']['version'], DocsApplication::SERVER_VERSION);
    }

    /**
     * @param array<string, string> $bodies catalogue body by URL; any other URL answers 404
     * @param array<string, string> $installed installed version by package
     * @return array{pages: list<DocsPage>, warnings: list<string>}
     */
    private function load(array $bodies, array $installed): array
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($bodies): MockResponse {
            $this->requested[] = $url;

            return isset($bodies[$url]) ? new MockResponse($bodies[$url]) : new MockResponse('', ['http_code' => 404]);
        });
        $cache = sys_get_temp_dir() . '/kinetis-mcp-docs-test-' . bin2hex(random_bytes(6));
        $fetcher = new DocsFetcher($cache, $client, static fn (string $package): ?string => $installed[$package] ?? null);

        return new DocsCatalogue($fetcher)->load();
    }

    /**
     * @param list<array{string, string}> $entries path and package of each page
     */
    private static function catalogue(array $entries): string
    {
        return json_encode(['version' => 1, 'pages' => array_map(
            static fn (array $entry): array => [
                'path' => $entry[0],
                'title' => 'Title',
                'description' => 'Description',
                'package' => $entry[1],
            ],
            $entries,
        )], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<DocsPage> $pages
     * @return list<string>
     */
    private static function uris(array $pages): array
    {
        return array_map(static fn (DocsPage $page): string => $page->uri(), $pages);
    }
}
