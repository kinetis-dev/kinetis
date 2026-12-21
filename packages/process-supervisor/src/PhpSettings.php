<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor;

/**
 * Warns once at start when the CLI process runs without opcache or its
 * JIT. PHP's CLI defaults leave both off, and every forked server
 * process inherits the supervisor's settings.
 *
 * @internal
 */
final class PhpSettings
{
    private function __construct() {}

    public static function warn(): void
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;

        foreach (self::problems($status) as $problem) {
            error_log($problem);
        }
    }

    /**
     * @param array<array-key, mixed>|false $status the result of `opcache_get_status(false)`
     *
     * @return list<string>
     */
    public static function problems(array|false $status): array
    {
        if ($status === false || ($status['opcache_enabled'] ?? false) !== true) {
            return ['Opcache is not running for the CLI; every request recompiles its scripts. Set opcache.enable_cli=1.'];
        }

        $jit = $status['jit'] ?? null;

        if (!is_array($jit) || ($jit['on'] ?? false) !== true) {
            return ['The JIT is off. Set opcache.jit=tracing and a non-zero opcache.jit_buffer_size.'];
        }

        return [];
    }
}
