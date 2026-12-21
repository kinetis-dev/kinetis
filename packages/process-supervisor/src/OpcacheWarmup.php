<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

use Composer\Autoload\ClassLoader;
use Throwable;

/**
 * Loads every class in the Composer classmap in the supervisor, before
 * it forks, so their scripts are compiled into opcache's shared memory
 * once and every server process starts with them instead of compiling
 * them itself.
 *
 * A class whose file lies under a `tests`, `Tests`, `testing` or
 * `Testing` directory is skipped. A class that throws while it loads,
 * such as one extending a class from an optional package that is not
 * installed, counts as failed and the warm-up goes on. A compile-time
 * fatal error cannot be caught and ends the process.
 *
 * @internal
 */
final class OpcacheWarmup
{
    private const string TEST_PATH = '~/(?:[Tt]ests|[Tt]esting)/~';

    private function __construct() {}

    public static function run(bool $enabled): void
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $reason = self::skipReason($enabled, $status);

        if ($reason !== null) {
            error_log("Skipped loading classes before the fork: {$reason}.");

            return;
        }

        $classMap = [];

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $classMap += $loader->getClassMap();
        }

        [$loaded, $failed] = self::load($classMap);

        error_log(sprintf('Loaded %d classes into opcache before the fork; %d failed to load.', $loaded, $failed));
    }

    /**
     * @param array<array-key, mixed>|false $status the result of `opcache_get_status(false)`
     */
    public static function skipReason(bool $enabled, array|false $status): ?string
    {
        if (!$enabled) {
            return 'APP_OPCACHE_WARMUP is off';
        }

        if ($status === false || ($status['opcache_enabled'] ?? false) !== true) {
            return 'opcache is not running';
        }

        return null;
    }

    /**
     * Autoloads each class of $classMap outside a test directory.
     *
     * @param array<string, string> $classMap class => file
     *
     * @return array{int, int} the classes loaded and the classes that failed
     */
    public static function load(array $classMap): array
    {
        $loaded = $failed = 0;

        foreach ($classMap as $class => $file) {
            if (preg_match(self::TEST_PATH, $file) === 1) {
                continue;
            }

            try {
                // Autoload once: a second include of a file that did not
                // declare $class would redeclare whatever it did declare.
                // class_exists() is also true for an enum.
                $exists = class_exists($class)
                    || interface_exists($class, false)
                    || trait_exists($class, false);
            } catch (Throwable) {
                $exists = false;
            }

            if ($exists) {
                $loaded++;
            } else {
                $failed++;
            }
        }

        return [$loaded, $failed];
    }
}
