<?php

declare(strict_types=1);

namespace Kinetis\HttpServer\Tests;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\HttpServer\StaticFileSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaticFileSettingsTest extends TestCase
{
    private string $project = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/kinetis-static-settings-' . bin2hex(random_bytes(6));
        mkdir($this->project . '/public', recursive: true);
        file_put_contents($this->project . '/file', '');
    }

    #[\Override]
    protected function tearDown(): void
    {
        unlink($this->project . '/file');
        rmdir($this->project . '/public');
        rmdir($this->project);
    }

    public function test_an_unset_or_empty_root_serves_no_files(): void
    {
        self::assertNull(StaticFileSettings::fromConfig(new Config([]), $this->project));
        self::assertNull(StaticFileSettings::fromConfig(new Config(['APP_STATIC_ROOT' => '']), $this->project));
    }

    public function test_a_relative_root_resolves_against_the_project_root(): void
    {
        $settings = StaticFileSettings::fromConfig(new Config(['APP_STATIC_ROOT' => 'public/']), $this->project);

        self::assertSame(realpath($this->project . '/public'), $settings?->root);
    }

    public function test_the_rules_are_kept_longest_prefix_first(): void
    {
        $settings = StaticFileSettings::fromConfig(new Config([
            'APP_STATIC_ROOT' => $this->project . '/public',
            'APP_STATIC_CACHE_CONTROL' => '/assets/=public, max-age=31536000, immutable;/assets/ext/=no-cache;/=no-store',
        ]), $this->project);

        self::assertSame([
            '/assets/ext/' => 'no-cache',
            '/assets/' => 'public, max-age=31536000, immutable',
            '/' => 'no-store',
        ], $settings?->cacheControl);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusals(): iterable
    {
        yield 'missing root' => [['APP_STATIC_ROOT' => 'missing'], 'APP_STATIC_ROOT must name a readable directory, got missing.'];
        yield 'root is a file' => [['APP_STATIC_ROOT' => 'file'], 'APP_STATIC_ROOT must name a readable directory, got file.'];
        yield 'CR LF' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => "/a/=no-cache\r\nSet-Cookie: x=1"], 'APP_STATIC_CACHE_CONTROL must not contain a control character.'];
        yield 'tab' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => "/a/=no-cache,\tprivate"], 'APP_STATIC_CACHE_CONTROL must not contain a control character.'];
        yield 'duplicate prefix' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => '/a/=no-cache;/a/=no-store'], 'APP_STATIC_CACHE_CONTROL names the prefix /a/ twice.'];
        yield 'relative prefix' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => 'a/=no-cache'], 'APP_STATIC_CACHE_CONTROL rules must read `/prefix=value`, got `a/=no-cache`.'];
        yield 'empty value' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => '/a/='], 'APP_STATIC_CACHE_CONTROL rules must read `/prefix=value`, got `/a/=`.'];
        yield 'no equals sign' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => '/a/'], 'APP_STATIC_CACHE_CONTROL rules must read `/prefix=value`, got `/a/`.'];
        yield 'empty rule' => [['APP_STATIC_ROOT' => 'public', 'APP_STATIC_CACHE_CONTROL' => '/a/=no-cache;'], 'APP_STATIC_CACHE_CONTROL rules must read `/prefix=value`, got ``.'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('refusals')]
    public function test_a_setting_it_cannot_honour_is_refused(array $values, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        StaticFileSettings::fromConfig(new Config($values), $this->project);
    }
}
