<?php

declare(strict_types=1);

namespace Kinetis\Cache\Exception;

use LogicException;

/**
 * An installed package declares a directory under an `extra.kinetis` key
 * that {@see \Kinetis\Cache\DiscoveryContext::packageDirectories()}
 * cannot accept: not a non-empty relative path, no such directory, or a
 * directory outside the package's install path. The declaration is a
 * defect in the package, never a stale artifact, so a build fails on it
 * and a boot never retries it as a fresh compile.
 */
final class InvalidPackageDirectoryException extends LogicException
{
    public static function declaration(string $package, string $key, mixed $value, string $reason): self
    {
        $declared = is_string($value) ? "\"{$value}\"" : 'a value of type ' . get_debug_type($value);

        return new self(
            "Package \"{$package}\" declares extra.kinetis.{$key} as {$declared}, which {$reason}."
            . ' It must be a relative path to an existing directory inside the package.',
        );
    }
}
