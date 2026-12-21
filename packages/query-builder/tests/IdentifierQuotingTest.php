<?php

declare(strict_types=1);

namespace Kinetis\QueryBuilder\Tests;

use Kinetis\QueryBuilder\Dialect;
use Kinetis\QueryBuilder\Dialect\MySqlDialect;
use Kinetis\QueryBuilder\Dialect\PostgresDialect;
use Kinetis\QueryBuilder\Query;
use Kinetis\QueryBuilder\Tests\Fixtures\FakeMysqlLink;
use Kinetis\QueryBuilder\Tests\Fixtures\FakePostgresLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins the quoted SQL text, the first time a name is quoted and when the
 * dialect's memo already holds it, and bounds that memo.
 */
final class IdentifierQuotingTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        new ReflectionProperty(MySqlDialect::class, 'quoted')->setValue(null, []);
        new ReflectionProperty(PostgresDialect::class, 'quoted')->setValue(null, []);
    }

    /** @return iterable<string, array{Query, string, string}> */
    public static function queries(): iterable
    {
        yield 'mysql' => [
            new Query(new FakeMysqlLink()),
            'we`ird',
            'SELECT `id`, `orders`.`total`, `we``ird` FROM `orders` WHERE `orders`.`id` = ? ORDER BY `we``ird` ASC',
        ];
        yield 'postgres' => [
            new Query(new FakePostgresLink()),
            'we"ird',
            'SELECT "id", "orders"."total", "we""ird" FROM "orders" WHERE "orders"."id" = ? ORDER BY "we""ird" ASC',
        ];
    }

    /** @return iterable<string, array{class-string<Dialect>}> */
    public static function dialects(): iterable
    {
        yield 'mysql' => [MySqlDialect::class];
        yield 'postgres' => [PostgresDialect::class];
    }

    #[DataProvider('queries')]
    public function test_plain_qualified_and_quote_bearing_names_compile_to_the_same_sql_on_every_call(Query $query, string $quoteBearing, string $sql): void
    {
        $build = static fn (): string => (clone $query)
            ->table('orders')
            ->select('id', 'orders.total', $quoteBearing)
            ->where('orders.id', '=', 1)
            ->orderBy($quoteBearing)
            ->toSelectSql()
            ->sql;

        self::assertSame($sql, $build());
        self::assertSame($sql, $build());
    }

    /** @param class-string<Dialect> $class */
    #[DataProvider('dialects')]
    public function test_the_memo_is_cleared_rather_than_grown_past_its_cap(string $class): void
    {
        $memo = new ReflectionProperty($class, 'quoted');
        $dialect = new $class();

        for ($i = 0; $i < 1024; $i++) {
            $dialect->quoteIdentifier("column_{$i}");
        }

        self::assertCount(1024, self::entries($memo));

        self::assertSame($dialect->quoteIdentifier('column_0'), $dialect->quoteIdentifier('column_0'));
        self::assertCount(1024, self::entries($memo));

        $dialect->quoteIdentifier('column_1024');
        self::assertSame(['column_1024'], array_keys(self::entries($memo)));
    }

    /** @param class-string<Dialect> $class */
    #[DataProvider('dialects')]
    public function test_a_long_identifier_is_quoted_without_entering_the_memo(string $class): void
    {
        $memo = new ReflectionProperty($class, 'quoted');
        $long = str_repeat('a', 129);

        self::assertSame(
            $class === MySqlDialect::class ? "`{$long}`" : "\"{$long}\"",
            new $class()->quoteIdentifier($long),
        );
        self::assertSame([], self::entries($memo));
    }

    /** @return array<string, string> */
    private static function entries(ReflectionProperty $memo): array
    {
        /** @var array<string, string> */
        return $memo->getValue();
    }
}
