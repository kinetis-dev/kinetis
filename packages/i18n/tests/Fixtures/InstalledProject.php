<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

/**
 * A throwaway project root whose vendor/composer/installed.json lists
 * fixture packages in a chosen order, each linked into vendor/ from its
 * fixture directory.
 */
final class InstalledProject
{
    public const string PACKAGES = __DIR__ . '/PackagesProject';

    public const string WIDGETS = self::PACKAGES . '/vendor/acme/widgets';

    public const string GADGETS = self::PACKAGES . '/vendor/acme/gadgets';

    public const string CLASHING = __DIR__ . '/ClashingPackage';

    /**
     * @param array<string, array{string, mixed}> $packages package name => fixture directory and extra.kinetis.lang, in install order
     */
    public static function create(array $packages, bool $withProjectLang = false): string
    {
        $root = sys_get_temp_dir() . '/kinetis-i18n-installed-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor/composer', recursive: true);
        $installed = [];

        foreach ($packages as $name => [$directory, $lang]) {
            @mkdir(dirname("{$root}/vendor/{$name}"), recursive: true);
            symlink($directory, "{$root}/vendor/{$name}");
            $installed[] = ['name' => $name, 'install-path' => "../{$name}", 'extra' => ['kinetis' => ['lang' => $lang]]];
        }

        file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => $installed]));

        if ($withProjectLang) {
            symlink(self::PACKAGES . '/lang', $root . '/lang');
        }

        return $root;
    }

    public static function remove(string $root): void
    {
        @unlink($root . '/lang');

        foreach (glob($root . '/vendor/*/*') ?: [] as $entry) {
            is_link($entry) || is_file($entry) ? unlink($entry) : rmdir($entry);
        }

        foreach (glob($root . '/vendor/*') ?: [] as $entry) {
            rmdir($entry);
        }

        rmdir($root . '/vendor');
        rmdir($root);
    }
}
