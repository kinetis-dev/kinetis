<?php

declare(strict_types=1);

namespace Kinetis\Tools\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../validate-docs-catalogue.php';

final class ValidateDocsCatalogueTest extends TestCase
{
    private const array PACKAGES = ['kinetis/framework', 'kinetis/queue'];

    private string $docs;

    #[\Override]
    protected function setUp(): void
    {
        $this->docs = sys_get_temp_dir() . '/kinetis-docs-catalogue-' . bin2hex(random_bytes(6));
        mkdir($this->docs, 0o755, recursive: true);
        file_put_contents("{$this->docs}/index.md", "# Kinetis\n");
        file_put_contents("{$this->docs}/queue.md", "# Queue\n");
    }

    public function test_a_catalogue_listing_every_page_is_valid(): void
    {
        self::assertSame([], docsCatalogueProblems(self::catalogue(), $this->docs, self::PACKAGES));
    }

    public function test_the_published_catalogue_is_valid(): void
    {
        $catalogue = json_decode((string) file_get_contents(DOCS_CATALOGUE_PATH), true, flags: JSON_THROW_ON_ERROR);
        $names = array_values(array_filter(array_column(loadManifest()['packages'], 'name'), is_string(...)));

        self::assertSame([], docsCatalogueProblems($catalogue, PROJECT_ROOT . '/docs', $names));
    }

    public function test_a_path_with_no_page_is_rejected(): void
    {
        $catalogue = self::catalogue();
        $catalogue['pages'][] = self::page('absent.md', 'kinetis/framework');

        self::assertSame(
            ['pages[2] (absent.md): no such page under docs/.'],
            docsCatalogueProblems($catalogue, $this->docs, self::PACKAGES),
        );
    }

    public function test_a_package_outside_the_manifest_is_rejected(): void
    {
        $catalogue = self::catalogue();
        $catalogue['pages'][1]['package'] = 'kinetis/nowhere';

        self::assertSame(
            ['pages[1] (queue.md): kinetis/nowhere is not a package in packages.manifest.json.'],
            docsCatalogueProblems($catalogue, $this->docs, self::PACKAGES),
        );
    }

    public function test_a_page_listed_twice_is_rejected(): void
    {
        $catalogue = self::catalogue();
        $catalogue['pages'][] = self::page('queue.md', 'kinetis/queue');

        self::assertSame(
            ['pages[2] (queue.md): listed more than once.'],
            docsCatalogueProblems($catalogue, $this->docs, self::PACKAGES),
        );
    }

    public function test_a_page_missing_from_the_catalogue_is_named(): void
    {
        file_put_contents("{$this->docs}/orm.md", "# ORM\n");

        self::assertSame(
            ['docs/orm.md is not in the catalogue.'],
            docsCatalogueProblems(self::catalogue(), $this->docs, self::PACKAGES),
        );
    }

    public function test_a_path_escaping_docs_is_rejected(): void
    {
        $catalogue = self::catalogue();
        $catalogue['pages'][1]['path'] = '../README.md';

        self::assertContains(
            'pages[1] (../README.md): a path is a relative .md path of lowercase segments.',
            docsCatalogueProblems($catalogue, $this->docs, self::PACKAGES),
        );
    }

    public function test_the_schema_is_enforced(): void
    {
        self::assertSame(['The catalogue must be a JSON object.'], docsCatalogueProblems([], $this->docs, []));

        $catalogue = self::catalogue();
        $catalogue['version'] = 2;
        $catalogue['pages'][0]['extra'] = 'x';
        $catalogue['pages'][1]['title'] = '';

        self::assertSame([
            '"version" must be 1.',
            'pages[0] must carry exactly path, title, description, package.',
            'pages[1].title must be a non-empty string.',
        ], docsCatalogueProblems($catalogue, $this->docs, self::PACKAGES));
    }

    /** @return array{version: int, pages: list<array<string, string>>} */
    private static function catalogue(): array
    {
        return ['version' => 1, 'pages' => [
            self::page('index.md', 'kinetis/framework'),
            self::page('queue.md', 'kinetis/queue'),
        ]];
    }

    /** @return array<string, string> */
    private static function page(string $path, string $package): array
    {
        return ['path' => $path, 'title' => 'Title', 'description' => 'Description', 'package' => $package];
    }
}
