<?php

declare(strict_types=1);

namespace Kinetis\Migrations;

use Kinetis\Migrations\Exception\MigrationIntegrityException;

/**
 * One discovered migration file. $name is the filename without its `.php`
 * extension (e.g. "20260810143000_create_orders_table"). The timestamp
 * prefix every filename carries is what makes discover()'s plain lexical
 * sort() also a chronological one, and $name doubles as the identifier
 * MigrationRepositoryInterface tracks applied migrations by.
 */
final readonly class MigrationFile
{
    public function __construct(
        public string $name,
        public string $path,
    ) {}

    /**
     * Reflection-free by construction: a migration file's own `return new
     * class implements Migration {...};` is exactly what require() hands
     * back, the same pattern Kinetis\Cache\RoutesFile already uses for
     * bootstrap.php.
     */
    public function load(): Migration
    {
        // require, not require_once: a persistent worker may load() the
        // same migration file more than once across requests, and
        // require_once would return true instead of the Migration.
        /** @var Migration */
        return require $this->path; // NOSONAR
    }

    /**
     * SHA-256 of the file, recorded in the ledger when the migration is
     * applied and compared against it by every later command: the SQL a
     * database ran is the SQL in this file, or the command stops.
     *
     * @throws MigrationIntegrityException
     */
    public function checksum(): string
    {
        // Suppressed: hash_file() reports an unreadable file with a
        // native warning naming its path, which is the one thing this
        // failure keeps out of an operator's logs.
        $checksum = @hash_file('sha256', $this->path);

        if ($checksum === false) {
            throw MigrationIntegrityException::forMissingSource($this->name);
        }

        return $checksum;
    }

    /**
     * Sorted ascending by filename, not by filesystem creation order,
     * empty (not an error) when $migrationsPath doesn't exist yet, which
     * is the normal state before the first `migrate make` has ever run.
     *
     * @return list<self>
     */
    public static function discover(string $migrationsPath): array
    {
        if (!is_dir($migrationsPath)) {
            return [];
        }

        $paths = glob($migrationsPath . '/*.php');
        $paths = $paths === false ? [] : $paths;
        sort($paths);

        return array_map(
            static fn (string $path): self => new self(basename($path, '.php'), $path),
            $paths,
        );
    }
}
