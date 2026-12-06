<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Closure;
use Kinetis\Orm\EntityQuery;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Money;
use Kinetis\Orm\Tests\Fixtures\Quote;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A predicate, order or cursor names one field of an embeddable by its
 * path and reaches that field's column; the embeddable as a whole is
 * refused before SQL.
 */
final class EmbeddedQueryTest extends TestCase
{
    private SpyMysqlLink $link;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Quote::class]));
    }

    public function test_where_where_in_and_order_by_name_a_field_path_and_reach_its_column(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Quote::class)->query()
            ->where('price.amount', '>=', '100')
            ->whereIn('price.currency', ['EUR', 'USD'])
            ->where('contact.email', '=', new Email('ada@example.com'))
            ->where('cost.amount', '=', null)
            ->orderBy('price.amount', 'DESC')
            ->get();

        self::assertStringEndsWith(
            'WHERE `price_amount` >= ? AND `price_currency` IN (?, ?) AND `email` = ? AND `cost_amount` IS NULL '
                . 'ORDER BY `price_amount` DESC',
            $this->link->calls[0]['sql'],
        );
        self::assertSame([100, 'EUR', 'USD', 'ada@example.com'], $this->link->calls[0]['params']);
    }

    public function test_a_cursor_pages_over_a_field_column(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Quote::class)->query()->cursorPaginate(2, '1250', 'price.amount');

        self::assertStringContainsString('WHERE `price_amount` > ? ORDER BY `price_amount` ASC', $this->link->calls[0]['sql']);
        self::assertSame(['1250'], $this->link->calls[0]['params']);
    }

    /**
     * @return iterable<string, array{Closure(EntityQuery<Quote>): mixed}>
     */
    public static function wholeValues(): iterable
    {
        yield 'where()' => [static fn (EntityQuery $q): mixed => $q->where('price', '=', new Money(1, 'EUR'))->get()];
        yield 'whereIn()' => [static fn (EntityQuery $q): mixed => $q->whereIn('price', [new Money(1, 'EUR')])->get()];
        yield 'orderBy()' => [static fn (EntityQuery $q): mixed => $q->orderBy('price')->get()];
        yield 'cursorPaginate()' => [static fn (EntityQuery $q): mixed => $q->cursorPaginate(2, null, 'price')];
    }

    /** @param Closure(EntityQuery<Quote>): mixed $query */
    #[DataProvider('wholeValues')]
    public function test_an_embeddable_as_a_whole_is_refused_with_its_field_paths(Closure $query): void
    {
        try {
            $query($this->factory->open()->repository(Quote::class)->query());
            self::fail('Expected a MappingException.');
        } catch (MappingException $e) {
            self::assertSame(
                Quote::class . '::$price is an #[Embedded] value of several columns, so no predicate, order or cursor can '
                    . 'name it as a whole. Name one of its fields: price.amount, price.currency.',
                $e->getMessage(),
            );
        }

        self::assertSame([], $this->link->calls);
    }
}
