<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor\Tests;

use Kinetis\ProcessSupervisor\PhpSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpSettingsTest extends TestCase
{
    public function test_it_reports_nothing_when_opcache_and_the_jit_run(): void
    {
        self::assertSame([], PhpSettings::problems(['opcache_enabled' => true, 'jit' => ['on' => true]]));
    }

    public function test_it_names_enable_cli_when_opcache_is_not_running(): void
    {
        foreach ([false, [], ['opcache_enabled' => false, 'jit' => ['on' => true]]] as $status) {
            $problems = PhpSettings::problems($status);

            self::assertCount(1, $problems);
            self::assertStringContainsString('opcache.enable_cli=1', $problems[0]);
        }
    }

    public function test_it_names_the_jit_settings_when_only_the_jit_is_off(): void
    {
        foreach ([['opcache_enabled' => true, 'jit' => ['on' => false]], ['opcache_enabled' => true]] as $status) {
            $problems = PhpSettings::problems($status);

            self::assertCount(1, $problems);
            self::assertStringContainsString('opcache.jit=tracing', $problems[0]);
            self::assertStringContainsString('opcache.jit_buffer_size', $problems[0]);
        }
    }

    /**
     * @param list<string> $flags
     */
    #[DataProvider('processes')]
    public function test_warn_logs_each_problem_once_per_start(array $flags, int $warnings, ?string $setting): void
    {
        $command = [PHP_BINARY, '-n', ...$flags, __DIR__ . '/Fixtures/php-settings.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        self::assertSame($warnings, substr_count($stderr, 'opcache.'), $stderr);

        if ($setting !== null) {
            self::assertStringContainsString($setting, $stderr);
        }
    }

    /**
     * @return iterable<string, array{list<string>, int, ?string}>
     */
    public static function processes(): iterable
    {
        $opcache = ['-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=1'];

        yield 'opcache off for the CLI' => [['-d', 'zend_extension=opcache', '-d', 'opcache.enable_cli=0'], 1, 'opcache.enable_cli=1'];
        yield 'jit disabled' => [[...$opcache, '-d', 'opcache.jit=disable'], 2, 'opcache.jit=tracing'];
        yield 'both on' => [[...$opcache, '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=16M'], 0, null];
    }
}
