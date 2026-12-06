<?php

declare(strict_types=1);

namespace Kinetis\Tests\Cache;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\InvalidPackageDirectoryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class PackageDirectoriesTest extends TestCase
{
    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kinetis-package-directories-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/vendor/composer', recursive: true);
        mkdir($this->root . '/vendor/acme/widgets/lang/en', recursive: true);
        mkdir($this->root . '/vendor/acme/gadgets/resources/lang', recursive: true);
        mkdir($this->root . '/vendor/acme/plain', recursive: true);
        touch($this->root . '/vendor/acme/widgets/README.md');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    /**
     * @param array<string, mixed> $kinetis extra.kinetis by package name
     */
    private function install(array $kinetis): void
    {
        $packages = [];

        foreach ($kinetis as $name => $extra) {
            $packages[] = ['name' => $name, 'install-path' => '../' . $name, 'extra' => ['kinetis' => $extra]];
        }

        $packages[] = ['name' => 'acme/plain', 'install-path' => '../acme/plain'];

        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => $packages]));
    }

    public function test_declared_directories_resolve_inside_each_package_sorted_by_name(): void
    {
        $this->install([
            'acme/widgets' => ['lang' => 'lang'],
            'acme/gadgets' => ['lang' => 'resources/lang/', 'scan' => 'Acme\\Gadgets\\'],
        ]);

        $directories = new DiscoveryContext($this->root)->packageDirectories('lang');

        self::assertSame(
            [
                'acme/gadgets' => realpath($this->root . '/vendor/acme/gadgets/resources/lang'),
                'acme/widgets' => realpath($this->root . '/vendor/acme/widgets/lang'),
            ],
            $directories,
        );
    }

    public function test_install_order_does_not_change_the_result(): void
    {
        $this->install(['acme/widgets' => ['lang' => 'lang'], 'acme/gadgets' => ['lang' => 'resources/lang']]);
        $forward = new DiscoveryContext($this->root)->packageDirectories('lang');

        $this->install(['acme/gadgets' => ['lang' => 'resources/lang'], 'acme/widgets' => ['lang' => 'lang']]);

        self::assertSame($forward, new DiscoveryContext($this->root)->packageDirectories('lang'));
    }

    public function test_a_package_without_the_key_and_a_project_without_installed_json_contribute_nothing(): void
    {
        $this->install(['acme/widgets' => ['scan' => 'Acme\\Widgets\\']]);

        self::assertSame([], new DiscoveryContext($this->root)->packageDirectories('lang'));
        self::assertSame([], new DiscoveryContext($this->root . '/vendor/acme/plain')->packageDirectories('lang'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'a list' => [['lang'], 'declares extra.kinetis.lang as a value of type array, which is not a non-empty string'];
        yield 'an integer' => [1, 'declares extra.kinetis.lang as a value of type int, which is not a non-empty string'];
        yield 'an empty string' => ['', 'declares extra.kinetis.lang as "", which is not a non-empty string'];
        yield 'an absolute path' => ['/etc', 'declares extra.kinetis.lang as "/etc", which is an absolute path'];
        yield 'a missing directory' => ['translations', 'declares extra.kinetis.lang as "translations", which is not an existing directory'];
        yield 'a file' => ['README.md', 'declares extra.kinetis.lang as "README.md", which is not an existing directory'];
        yield 'a path escaping the package' => ['../gadgets/resources/lang', 'declares extra.kinetis.lang as "../gadgets/resources/lang", which resolves to '];
    }

    #[DataProvider('invalidDeclarations')]
    public function test_an_invalid_declaration_fails_naming_the_package_key_and_value(mixed $value, string $expected): void
    {
        $this->install(['acme/widgets' => ['lang' => $value]]);

        try {
            new DiscoveryContext($this->root)->packageDirectories('lang');
            self::fail('An invalid extra.kinetis.lang must fail.');
        } catch (InvalidPackageDirectoryException $e) {
            self::assertStringStartsWith('Package "acme/widgets" ' . $expected, $e->getMessage());
        }
    }

    public function test_a_symlink_leaving_the_package_is_refused(): void
    {
        symlink($this->root . '/vendor/acme/gadgets/resources/lang', $this->root . '/vendor/acme/widgets/linked');
        $this->install(['acme/widgets' => ['lang' => 'linked']]);

        $this->expectException(InvalidPackageDirectoryException::class);
        $this->expectExceptionMessage('outside the package');

        new DiscoveryContext($this->root)->packageDirectories('lang');
    }
}
