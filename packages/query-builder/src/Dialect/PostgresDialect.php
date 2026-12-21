<?php

declare(strict_types=1);

namespace Kinetis\QueryBuilder\Dialect;

use Kinetis\QueryBuilder\Dialect;
use Kinetis\Persistence\Contract\SqlResult;

final class PostgresDialect implements Dialect
{
    private const int QUOTED_CAP = 1024;

    private const int QUOTED_KEY_BYTES = 128;

    /**
     * Identifier => quoted identifier, shared by every Query in the
     * worker: an entry is a pure function of its key and holds nothing
     * else. An identifier can come from caller input (an orderBy()
     * column), so the memo keeps at most QUOTED_CAP entries of at most
     * QUOTED_KEY_BYTES each.
     *
     * @var array<string, string>
     */
    // @phpstan-ignore kinetis.noStaticProperties (a pure, bounded name-to-quoted-name memo; no request state reaches it)
    private static array $quoted = [];

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return self::$quoted[$identifier] ?? self::rememberQuoted($identifier);
    }

    /** Clears a full memo rather than growing it past QUOTED_CAP. */
    private static function rememberQuoted(string $identifier): string
    {
        $quoted = self::quote($identifier);

        if (strlen($identifier) > self::QUOTED_KEY_BYTES) {
            return $quoted;
        }

        if (count(self::$quoted) >= self::QUOTED_CAP) {
            self::$quoted = [];
        }

        return self::$quoted[$identifier] = $quoted;
    }

    private static function quote(string $identifier): string
    {
        // Fast path for the overwhelmingly common shape: a plain,
        // unqualified identifier with nothing to escape. Identifier
        // quoting runs several times per compiled query, so the
        // explode/array_map/implode machinery below is reserved for
        // identifiers that actually need it.
        if (!str_contains($identifier, '.') && !str_contains($identifier, '"')) {
            return '"' . $identifier . '"';
        }

        return implode('.', array_map(
            static fn (string $part): string => '"' . str_replace('"', '""', $part) . '"',
            explode('.', $identifier),
        ));
    }

    #[\Override]
    public function limitOffset(?int $limit, ?int $offset): string
    {
        $sql = $limit === null ? '' : " LIMIT {$limit}";

        return $offset === null ? $sql : "{$sql} OFFSET {$offset}";
    }

    #[\Override]
    public function sharedLock(): string
    {
        return ' FOR SHARE';
    }

    #[\Override]
    public function admitsLimitedInSubquery(): bool
    {
        return true;
    }

    /**
     * No conflict target, so the row is skipped on a conflict with any
     * unique constraint and with an exclusion constraint as well.
     */
    #[\Override]
    public function insertOrIgnoreClause(array $columns): string
    {
        return ' ON CONFLICT DO NOTHING';
    }

    #[\Override]
    public function upsertClause(array $uniqueBy, array $update): string
    {
        return ' ON CONFLICT (' . implode(', ', array_map($this->quoteIdentifier(...), $uniqueBy)) . ') DO UPDATE SET '
            . implode(', ', array_map(
                function (string $column): string {
                    $quoted = $this->quoteIdentifier($column);

                    return "{$quoted} = EXCLUDED.{$quoted}";
                },
                $update,
            ));
    }

    #[\Override]
    public function insertGetIdClause(string $primaryKey): string
    {
        return ' RETURNING ' . $this->quoteIdentifier($primaryKey);
    }

    #[\Override]
    public function extractInsertedId(SqlResult $result, string $primaryKey): int|string|null
    {
        $value = $result->fetchRow()[$primaryKey] ?? null;

        return is_int($value) || is_string($value) ? $value : null;
    }

    #[\Override]
    public function literalFor(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        // Same policy as MySqlDialect: strings (and everything else)
        // always bind; the native pgsql driver's execute() uses real
        // server-side parameters, so inlining buys nothing worth the
        // escaping responsibility.
        return null;
    }
}
