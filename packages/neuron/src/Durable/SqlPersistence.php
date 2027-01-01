<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use Closure;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\Persistence\PersistenceListingInterface;
use Throwable;

/**
 * Neuron's workflow store in the `kinetis_neuron_records` table, over a
 * non-blocking link. Application-scoped: it holds the link and nothing
 * from a run.
 *
 * A row is keyed by the SHA-256 of the partition name and the record key;
 * the name itself is stored too, for partitions() and to refuse a hash
 * that names another partition. Values are base64 text: PHP's serialize()
 * writes NUL bytes for protected properties, and Postgres refuses a string
 * parameter that holds one.
 *
 * Each conditional operation is one transaction on one connection: it
 * locks the condition row with SELECT ... FOR UPDATE and compares the
 * decoded bytes in PHP before it writes. An UPDATE ... WHERE value = ?
 * swap would misreport on MySQL, which counts changed rows rather than
 * matched ones, so rewriting an unchanged value reads as a lost swap.
 *
 * A deadlock or lock-wait timeout surfaces as the driver's QueryException;
 * Neuron fails the segment, and an inputless continuation resumes it.
 *
 * The link must be a pool: a run with parallel branches commits from
 * several Fibers, each in its own transaction.
 */
final readonly class SqlPersistence implements PersistenceInterface, PersistenceListingInterface
{
    /** Matches MEDIUMTEXT on MySQL; the same ceiling applies on Postgres. */
    public const int MAX_ENCODED_VALUE_BYTES = 16_777_215;

    public const int MAX_KEY_BYTES = 1024;

    public const int MAX_PARTITION_CHARACTERS = 255;

    private const string TABLE = 'kinetis_neuron_records';

    private const int PAGE = 500;

    public function __construct(private MysqlLink|PostgresLink $link) {}

    #[\Override]
    public function get(string $partition, string $key): ?string
    {
        $hash = $this->hash($partition);
        $this->assertKey($key);

        $row = $this->link->execute(
            'SELECT partition_name, value FROM ' . self::TABLE . ' WHERE partition_hash = ? AND record_key = ?',
            [$hash, $key],
        )->fetchRow();

        return $row === null ? null : $this->decode($row, $partition);
    }

    #[\Override]
    public function initializeIfAbsent(
        string $partition,
        string $conditionKey,
        string $initialValue,
        array $records = [],
    ): bool {
        $hash = $this->hash($partition);
        unset($records[$conditionKey]);
        $rows = $this->rows($partition, $hash, [$conditionKey => $initialValue] + $records);

        return $this->atomically(function (SqlTransaction $tx) use ($rows): bool {
            // @phpstan-ignore offsetAccess.notFound (rows() gives one row per record, and the condition key is one)
            if ($this->insertIfAbsent($tx, $rows[0]) === 0) {
                return false;
            }

            $this->upsert($tx, \array_slice($rows, 1));

            return true;
        });
    }

    #[\Override]
    public function writeIfUnchanged(
        string $partition,
        string $conditionKey,
        string $expectedValue,
        array $records,
    ): bool {
        $hash = $this->hash($partition);
        $this->assertKey($conditionKey);
        $rows = $this->rows($partition, $hash, $records);

        return $this->atomically(function (SqlTransaction $tx) use ($partition, $hash, $conditionKey, $expectedValue, $rows): bool {
            if (!$this->holds($tx, $partition, $hash, $conditionKey, $expectedValue)) {
                return false;
            }

            $this->upsert($tx, $rows);

            return true;
        });
    }

    #[\Override]
    public function deleteIfUnchanged(string $partition, string $conditionKey, string $expectedValue): bool
    {
        $hash = $this->hash($partition);
        $this->assertKey($conditionKey);

        return $this->atomically(function (SqlTransaction $tx) use ($partition, $hash, $conditionKey, $expectedValue): bool {
            if (!$this->holds($tx, $partition, $hash, $conditionKey, $expectedValue)) {
                return false;
            }

            $tx->execute('DELETE FROM ' . self::TABLE . ' WHERE partition_hash = ?', [$hash]);

            return true;
        });
    }

    /**
     * Pages through the partitions in hash order, PAGE names per query,
     * so a listing of any size holds one page in memory and no
     * transaction between pages.
     *
     * @return iterable<string>
     */
    #[\Override]
    public function partitions(string $prefix = ''): iterable
    {
        $pattern = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $after = '';

        do {
            $rows = $this->link->execute(
                'SELECT DISTINCT partition_hash, partition_name FROM ' . self::TABLE
                . " WHERE partition_hash > ? AND partition_name LIKE ? ESCAPE '!'"
                . ' ORDER BY partition_hash LIMIT ' . self::PAGE,
                [$after, $pattern],
            );

            $count = 0;
            /** @var array{partition_hash: string, partition_name: string} $row */
            foreach ($rows as $row) {
                $count++;
                $after = $row['partition_hash'];
                $name = $row['partition_name'];

                // The SQL filter compares characters; the contract compares bytes.
                if (str_starts_with($name, $prefix)) {
                    yield $name;
                }
            }
        } while ($count === self::PAGE);
    }

    /**
     * @param Closure(SqlTransaction): bool $work
     */
    private function atomically(Closure $work): bool
    {
        $tx = $this->link->beginTransaction();

        try {
            $done = $work($tx);
        } catch (Throwable $e) {
            try {
                $tx->rollback();
            } catch (Throwable) {
                // The original failure is the one to report; the driver
                // discards a connection whose rollback failed.
            }

            throw $e;
        }

        if ($done) {
            $tx->commit();
        } else {
            $tx->rollback();
        }

        return $done;
    }

    private function holds(SqlTransaction $tx, string $partition, string $hash, string $key, string $expected): bool
    {
        $row = $tx->execute(
            'SELECT partition_name, value FROM ' . self::TABLE . ' WHERE partition_hash = ? AND record_key = ? FOR UPDATE',
            [$hash, $key],
        )->fetchRow();

        return $row !== null && $this->decode($row, $partition) === $expected;
    }

    /**
     * @param list<string> $row
     */
    private function insertIfAbsent(SqlTransaction $tx, array $row): int
    {
        $sql = 'INSERT INTO ' . self::TABLE . ' (partition_hash, record_key, partition_name, value) VALUES (?, ?, ?, ?)'
            . ($this->link instanceof PostgresLink
                ? ' ON CONFLICT (partition_hash, record_key) DO NOTHING'
                // Not INSERT IGNORE, which also turns a too-long value into a warning.
                : ' ON DUPLICATE KEY UPDATE record_key = record_key');

        return $tx->execute($sql, $row)->getRowCount() ?? 0;
    }

    /**
     * @param list<list<string>> $rows
     */
    private function upsert(SqlTransaction $tx, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $sql = 'INSERT INTO ' . self::TABLE . ' (partition_hash, record_key, partition_name, value) VALUES '
            . implode(', ', array_fill(0, \count($rows), '(?, ?, ?, ?)'))
            . ($this->link instanceof PostgresLink
                ? ' ON CONFLICT (partition_hash, record_key) DO UPDATE SET value = EXCLUDED.value'
                // VALUES() is the spelling MySQL and MariaDB share.
                : ' ON DUPLICATE KEY UPDATE value = VALUES(value)');

        $tx->execute($sql, array_merge(...$rows));
    }

    /**
     * @param array<array-key, string> $records
     * @return list<list<string>>
     */
    private function rows(string $partition, string $hash, array $records): array
    {
        $rows = [];
        foreach ($records as $key => $value) {
            $key = (string) $key;
            $this->assertKey($key);
            $encoded = base64_encode($value);

            if (\strlen($encoded) > self::MAX_ENCODED_VALUE_BYTES) {
                throw new PersistenceException(
                    "Workflow record '{$key}' is " . \strlen($value) . ' bytes, which encodes past the '
                    . self::MAX_ENCODED_VALUE_BYTES . '-byte value column of ' . self::TABLE . '.',
                );
            }

            $rows[] = [$hash, $key, $partition, $encoded];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row, string $partition): string
    {
        if (($row['partition_name'] ?? null) !== $partition) {
            throw new PersistenceException("Partition '{$partition}' shares its hash with another partition in " . self::TABLE . '.');
        }

        $stored = $row['value'] ?? null;
        $value = \is_string($stored) ? base64_decode($stored, true) : false;
        if ($value === false) {
            throw new PersistenceException("A record of partition '{$partition}' in " . self::TABLE . ' is not valid base64.');
        }

        return $value;
    }

    private function hash(string $partition): string
    {
        if (
            $partition === ''
            || !mb_check_encoding($partition, 'UTF-8')
            || mb_strlen($partition, 'UTF-8') > self::MAX_PARTITION_CHARACTERS
        ) {
            throw new PersistenceException(
                'A partition name for ' . self::TABLE . ' must be 1 to ' . self::MAX_PARTITION_CHARACTERS . ' UTF-8 characters.',
            );
        }

        return hash('sha256', $partition);
    }

    private function assertKey(string $key): void
    {
        if ($key === '' || \strlen($key) > self::MAX_KEY_BYTES || !mb_check_encoding($key, 'UTF-8')) {
            throw new PersistenceException(
                'A record key for ' . self::TABLE . ' must be 1 to ' . self::MAX_KEY_BYTES . ' bytes of UTF-8.',
            );
        }
    }
}
