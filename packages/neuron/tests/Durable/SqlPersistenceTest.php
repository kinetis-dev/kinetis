<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Durable\SqlPersistence;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use NeuronAI\Exceptions\PersistenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Kinetis\Async\concurrently;

/**
 * Neuron's storage contract on real MySQL and Postgres. Environment-gated;
 * see {@see Backend}.
 */
final class SqlPersistenceTest extends TestCase
{
    /** @var list<MysqlLink|PostgresLink> */
    private array $links = [];

    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            $link->close();
        }
        $this->links = [];
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_one_of_two_concurrent_swaps_from_the_same_value_wins(string $dialect): void
    {
        $store = $this->store($dialect);
        $other = new SqlPersistence($this->link($dialect));

        for ($round = 0; $round < 20; $round++) {
            $partition = "race:{$round}";
            self::assertTrue($store->initializeIfAbsent($partition, '__control', 'v0'));

            $results = concurrently([
                static fn (): bool => $store->writeIfUnchanged($partition, '__control', 'v0', ['__control' => 'a', 'step' => 'a']),
                static fn (): bool => $other->writeIfUnchanged($partition, '__control', 'v0', ['__control' => 'b', 'step' => 'b']),
            ]);

            self::assertCount(1, array_filter($results), "round {$round}: exactly one swap wins");
            $winner = $results[0] ? 'a' : 'b';
            self::assertSame($winner, $store->get($partition, '__control'));
            self::assertSame($winner, $store->get($partition, 'step'), 'the loser wrote none of its records');
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_value_differing_in_one_byte_is_not_swapped(string $dialect): void
    {
        $store = $this->store($dialect);
        $store->initializeIfAbsent('p', '__control', "abc\x00def");

        self::assertFalse($store->writeIfUnchanged('p', '__control', "abc\x00deg", ['__control' => 'x', 'other' => 'x']));
        self::assertFalse($store->writeIfUnchanged('p', '__control', "abc\x00de", ['__control' => 'x']));
        self::assertFalse($store->writeIfUnchanged('p', '__control', "ABC\x00def", ['__control' => 'x']));
        self::assertFalse($store->deleteIfUnchanged('p', '__control', "abc\x00deF"));
        self::assertSame("abc\x00def", $store->get('p', '__control'));
        self::assertNull($store->get('p', 'other'));
        self::assertFalse($store->writeIfUnchanged('absent', '__control', 'v', ['__control' => 'x']));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_every_byte_value_round_trips(string $dialect): void
    {
        $store = $this->store($dialect);
        $bytes = implode('', array_map(\chr(...), range(0, 255)));
        $serialized = serialize(new ProtectedHolder());

        self::assertStringContainsString("\x00*\x00", $serialized);
        self::assertTrue($store->initializeIfAbsent('bytes', '__control', $bytes, ['state' => $serialized]));
        self::assertSame($bytes, $store->get('bytes', '__control'));
        self::assertSame($serialized, $store->get('bytes', 'state'));
        self::assertTrue($store->writeIfUnchanged('bytes', '__control', $bytes, ['__control' => strrev($bytes)]));
        self::assertSame(strrev($bytes), $store->get('bytes', '__control'));
    }

    /**
     * MySQL reports an unchanged row as 0 affected rows; a swap that
     * rewrites the condition record with its own value still succeeds.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_rewriting_the_condition_record_unchanged_succeeds(string $dialect): void
    {
        $store = $this->store($dialect);
        $store->initializeIfAbsent('p', '__control', 'same');

        self::assertTrue($store->writeIfUnchanged('p', '__control', 'same', ['__control' => 'same']));
        self::assertTrue($store->writeIfUnchanged('p', '__control', 'same', ['__control' => 'same', 'memo' => 'm']));
        self::assertTrue($store->writeIfUnchanged('p', '__control', 'same', []));
        self::assertSame('m', $store->get('p', 'memo'));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_initializing_an_existing_key_writes_nothing(string $dialect): void
    {
        $store = $this->store($dialect);

        self::assertTrue($store->initializeIfAbsent('p', '__control', 'first', ['__ignition' => 'i1']));
        self::assertFalse($store->initializeIfAbsent('p', '__control', 'second', ['__ignition' => 'i2', 'extra' => 'e']));
        self::assertSame('first', $store->get('p', '__control'));
        self::assertSame('i1', $store->get('p', '__ignition'));
        self::assertNull($store->get('p', 'extra'));
    }

    /**
     * MySQL's next-key locks span the gap after a deleted partition, which
     * an insert into a neighbouring hash falls into.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_concurrent_initializes_and_deletes_of_neighbouring_partitions_all_succeed(string $dialect): void
    {
        $store = $this->store($dialect);
        $names = array_map(static fn (int $i): string => "agent:neighbour:{$i}", range(0, 59));
        usort($names, static fn (string $a, string $b): int => hash('sha256', $a) <=> hash('sha256', $b));

        $existing = [];
        $fresh = [];
        foreach ($names as $index => $name) {
            if ($index % 2 === 0) {
                $store->initializeIfAbsent($name, '__control', 'c', ['__ignition' => 'i', 'step' => 's']);
                $existing[] = $name;
            } else {
                $fresh[] = $name;
            }
        }

        $tasks = [];
        foreach ($existing as $index => $name) {
            $tasks[] = static fn (): bool => $store->deleteIfUnchanged($name, '__control', 'c');
            $tasks[] = static fn (): bool => $store->initializeIfAbsent($fresh[$index], '__control', 'n', ['__ignition' => 'i']);
        }

        self::assertSame(array_fill(0, \count($tasks), true), concurrently($tasks));

        foreach ($existing as $name) {
            self::assertNull($store->get($name, '__control'));
            self::assertNull($store->get($name, 'step'));
        }
        foreach ($fresh as $name) {
            self::assertSame('n', $store->get($name, '__control'));
        }
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_delete_removes_the_whole_partition_and_nothing_else(string $dialect): void
    {
        $store = $this->store($dialect);
        $store->initializeIfAbsent('a', '__control', 'c', ['__ignition' => 'i', 'run/step-0' => 's', 'run/step-0::memo' => 'm']);
        $store->initializeIfAbsent('b', '__control', 'c', ['__ignition' => 'i']);

        self::assertTrue($store->deleteIfUnchanged('a', '__control', 'c'));

        foreach (['__control', '__ignition', 'run/step-0', 'run/step-0::memo'] as $key) {
            self::assertNull($store->get('a', $key));
        }
        self::assertSame('c', $store->get('b', '__control'));
        self::assertSame('i', $store->get('b', '__ignition'));
        self::assertFalse($store->deleteIfUnchanged('a', '__control', 'c'), 'nothing is left to delete');
        self::assertTrue($store->initializeIfAbsent('a', '__control', 'again'), 'a deleted partition can start again');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_value_past_the_column_fails_loudly_and_writes_nothing(string $dialect): void
    {
        $store = $this->store($dialect);
        $store->initializeIfAbsent('p', '__control', 'c');
        $oversize = str_repeat('x', intdiv(SqlPersistence::MAX_ENCODED_VALUE_BYTES, 4) * 3 + 3);

        try {
            $store->writeIfUnchanged('p', '__control', 'c', ['__control' => 'd', 'big' => $oversize]);
            self::fail('an oversize value must not be stored');
        } catch (PersistenceException $e) {
            self::assertStringContainsString("'big'", $e->getMessage());
        }

        self::assertSame('c', $store->get('p', '__control'));
        self::assertNull($store->get('p', 'big'));

        $this->expectException(PersistenceException::class);
        $store->initializeIfAbsent('q', '__control', 'c', [str_repeat('k', SqlPersistence::MAX_KEY_BYTES + 1) => 'v']);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_partition_names_are_stored_and_listed_exactly(string $dialect): void
    {
        $store = $this->store($dialect);
        $names = [
            'agent:100%',
            'agent:1000',
            'agent:a_b',
            'agent:aXb',
            'agent:Ünïcødé ✓',
            'agent:ünïcødé ✓',
            'agent:!x',
            'other:agent:',
            str_repeat('🙂', 255),
        ];

        foreach ($names as $name) {
            self::assertTrue($store->initializeIfAbsent($name, '__control', $name));
        }
        foreach ($names as $name) {
            self::assertSame($name, $store->get($name, '__control'));
        }

        self::assertEqualsCanonicalizing($names, iterator_to_array($store->partitions(), false));
        self::assertEqualsCanonicalizing(array_slice($names, 0, 7), iterator_to_array($store->partitions('agent:'), false));
        self::assertSame(['agent:100%'], iterator_to_array($store->partitions('agent:100%'), false));
        self::assertSame(['agent:a_b'], iterator_to_array($store->partitions('agent:a_'), false));
        self::assertSame(['agent:Ünïcødé ✓'], iterator_to_array($store->partitions('agent:Ü'), false));
        self::assertSame(['agent:!x'], iterator_to_array($store->partitions('agent:!'), false));
        self::assertSame([], iterator_to_array($store->partitions('agent:a%'), false));

        $this->expectException(PersistenceException::class);
        $store->get(str_repeat('🙂', 256), '__control');
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_the_listing_pages_past_one_query(string $dialect): void
    {
        $link = $this->link($dialect);
        Backend::migrate($link);
        $store = new SqlPersistence($link);

        $tasks = [];
        foreach (range(1, 1210) as $i) {
            $tasks[] = static fn (): bool => $store->initializeIfAbsent("agent:{$i}", '__control', 'c', ['__ignition' => 'i']);
        }
        foreach (array_chunk($tasks, 50) as $chunk) {
            concurrently($chunk);
        }

        $listed = iterator_to_array($store->partitions('agent:'), false);
        self::assertCount(1210, $listed);
        self::assertCount(1210, array_unique($listed));
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql'}>
     */
    public static function dialects(): iterable
    {
        return Backend::dialects();
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private function store(string $dialect): SqlPersistence
    {
        $link = $this->link($dialect);
        Backend::migrate($link);

        return new SqlPersistence($link);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    private function link(string $dialect): MysqlLink|PostgresLink
    {
        return $this->links[] = Backend::link($dialect);
    }
}

final class ProtectedHolder
{
    protected string $secret = 'kept';
}
