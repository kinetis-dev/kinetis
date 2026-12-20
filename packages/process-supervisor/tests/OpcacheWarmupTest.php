<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor\Tests;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kinetis\ProcessSupervisor\OpcacheWarmup;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The warm-up over a classmap of scripts written for each test, outside
 * this package's own `tests` directory, which the warm-up skips.
 */
final class OpcacheWarmupTest extends TestCase
{
    private string $root = '';

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            \assert($file instanceof SplFileInfo);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    public function test_it_loads_every_kind_of_class_and_counts_the_ones_that_fail(): void
    {
        $namespace = 'KinetisWarmup\\T' . bin2hex(random_bytes(4));

        $classMap = $this->write($namespace, [
            'Plain' => 'src/Plain.php',
            'Contract' => 'src/Contract.php',
            'Mixin' => 'src/Mixin.php',
            'Suit' => 'src/Suit.php',
            'Attestation' => 'src/Attestations/Attestation.php',
            'Orphan' => 'src/Orphan.php',
            'Throws' => 'src/Throws.php',
            'Absent' => 'src/Absent.php',
            'InTests' => 'tests/InTests.php',
            'InUpperTests' => 'src/Tests/InUpperTests.php',
            'InTesting' => 'src/Testing/InTesting.php',
            'InLowerTesting' => 'lib/testing/InLowerTesting.php',
        ], [
            'Plain' => 'final class Plain {}',
            'Contract' => 'interface Contract {}',
            'Mixin' => 'trait Mixin {}',
            'Suit' => 'enum Suit { case Hearts; }',
            'Attestation' => 'final class Attestation {}',
            'Orphan' => 'final class Orphan extends \\KinetisWarmup\\NotInstalled\\Base {}',
            'Throws' => 'throw new \\RuntimeException("an optional dependency is missing");',
            'Absent' => '',
            'InTests' => 'final class InTests {}',
            'InUpperTests' => 'final class InUpperTests {}',
            'InTesting' => 'final class InTesting {}',
            'InLowerTesting' => 'final class InLowerTesting {}',
        ]);

        $loader = new ClassLoader();
        $loader->addClassMap($classMap);
        $loader->register();

        try {
            self::assertSame([5, 3], OpcacheWarmup::load($classMap));
        } finally {
            $loader->unregister();
        }

        self::assertTrue(class_exists("{$namespace}\\Plain", false));
        self::assertTrue(interface_exists("{$namespace}\\Contract", false));
        self::assertTrue(trait_exists("{$namespace}\\Mixin", false));
        self::assertTrue(enum_exists("{$namespace}\\Suit", false));
        self::assertTrue(class_exists("{$namespace}\\Attestation", false), 'a directory that only contains "tests" is no test directory');

        foreach (['InTests', 'InUpperTests', 'InTesting', 'InLowerTesting'] as $skipped) {
            self::assertFalse(class_exists("{$namespace}\\{$skipped}", false), "{$skipped} lies in a test directory");
        }
    }

    public function test_it_is_skipped_when_off_or_without_opcache(): void
    {
        $running = ['opcache_enabled' => true];

        self::assertSame('APP_OPCACHE_WARMUP is off', OpcacheWarmup::skipReason(false, $running));
        self::assertSame('opcache is not running', OpcacheWarmup::skipReason(true, false));
        self::assertSame('opcache is not running', OpcacheWarmup::skipReason(true, ['opcache_enabled' => false]));
        self::assertNull(OpcacheWarmup::skipReason(true, $running));
    }

    /**
     * @param array<string, string> $paths short class name => path under the root
     * @param array<string, string> $bodies short class name => the script's code
     *
     * @return array<string, string> the classmap
     */
    private function write(string $namespace, array $paths, array $bodies): array
    {
        $this->root = sys_get_temp_dir() . '/kinetis-warmup-' . bin2hex(random_bytes(4));
        $classMap = [];

        foreach ($paths as $class => $path) {
            $file = "{$this->root}/{$path}";

            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }

            file_put_contents($file, "<?php\n\nnamespace {$namespace};\n\n{$bodies[$class]}\n");
            $classMap["{$namespace}\\{$class}"] = $file;
        }

        return $classMap;
    }
}
