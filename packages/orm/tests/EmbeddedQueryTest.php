<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Closure;
use Kinetis\Orm\EntityQuery;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Address;
use Kinetis\Orm\Tests\Fixtures\Bay;
use Kinetis\Orm\Tests\Fixtures\Contact;
use Kinetis\Orm\Tests\Fixtures\Dimensions;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Geo;
use Kinetis\Orm\Tests\Fixtures\Money;
use Kinetis\Orm\Tests\Fixtures\Quote;
use Kinetis\Orm\Tests\Fixtures\Rack;
use Kinetis\Orm\Tests\Fixtures\Site;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A predicate, order or cursor names one field of an embeddable by its
 * path and reaches that field's column. where() and whereIn() also compare
 * an embeddable as a whole, column by column; an order or cursor on it is
 * refused before SQL.
 */
final class EmbeddedQueryTest extends TestCase
{
    private SpyMysqlLink $link;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Quote::class, Site::class, Rack::class]));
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

    public function test_where_compares_an_embeddable_as_a_whole_column_by_column(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Quote::class)->query()
            ->where('price', '=', new Money(1250, 'EUR'))
            ->where('contact', ' = ', new Contact(new Email('ada@example.com')))
            ->where('cost', '=', null)
            ->get();

        self::assertStringEndsWith(
            'WHERE (`price_amount` = ? AND `price_currency` = ?) AND (`email` = ? AND `telephone` IS NULL) '
                . 'AND (`cost_amount` IS NULL AND `cost_currency` IS NULL)',
            $this->link->calls[0]['sql'],
        );
        self::assertSame([1250, 'EUR', 'ada@example.com'], $this->link->calls[0]['params']);
    }

    public function test_where_compares_a_nested_embeddable_and_one_holding_it_column_by_column(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Site::class)->query()
            ->where('address.geo', '=', new Geo(1.5, 2.5))
            ->where('address', '=', new Address('Main St', new Geo(1.5, 2.5)))
            ->where('mailing', '=', null)
            ->where('mailing.geo', '=', null)
            ->get();

        self::assertStringEndsWith(
            'WHERE (`address_geo_lat` = ? AND `address_geo_lng` = ?) '
                . 'AND (`address_street` = ? AND `address_geo_lat` = ? AND `address_geo_lng` = ? AND `address_at_lat` IS NULL AND `address_at_lng` IS NULL) '
                . 'AND (`mailing_street` IS NULL AND `mailing_geo_lat` IS NULL AND `mailing_geo_lng` IS NULL AND `mailing_at_lat` IS NULL '
                . 'AND `mailing_at_lng` IS NULL) AND (`mailing_geo_lat` IS NULL AND `mailing_geo_lng` IS NULL)',
            $this->link->calls[0]['sql'],
        );
        self::assertSame([1.5, 2.5, 'Main St', 1.5, 2.5], $this->link->calls[0]['params']);
    }

    public function test_where_in_matches_any_of_the_whole_values(): void
    {
        $this->link->queue([], []);
        $sites = $this->factory->open()->repository(Site::class);

        $sites->query()->whereIn('address.geo', [new Geo(1.0, 2.0), new Geo(3.0, 4.0)])->where('id', '>', 0)->get();
        $sites->query()->whereIn('mailing.pin', ['key' => new Geo(5.0, 6.0), 'other' => null])->get();

        self::assertStringEndsWith(
            'WHERE ((`address_geo_lat` = ? AND `address_geo_lng` = ?) OR (`address_geo_lat` = ? AND `address_geo_lng` = ?)) AND `id` > ?',
            $this->link->calls[0]['sql'],
        );
        self::assertSame([1.0, 2.0, 3.0, 4.0, 0], $this->link->calls[0]['params']);
        self::assertStringEndsWith(
            'WHERE ((`mailing_at_lat` = ? AND `mailing_at_lng` = ?) OR (`mailing_at_lat` IS NULL AND `mailing_at_lng` IS NULL))',
            $this->link->calls[1]['sql'],
        );
        self::assertSame([5.0, 6.0], $this->link->calls[1]['params']);
    }

    public function test_where_in_an_empty_list_of_whole_values_matches_no_row(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Quote::class)->query()->whereIn('price', [])->get();

        self::assertStringEndsWith('WHERE 1 = 0', $this->link->calls[0]['sql']);
        self::assertSame([], $this->link->calls[0]['params']);
    }

    public function test_a_required_level_whose_columns_are_all_null_is_compared_as_is_null(): void
    {
        $this->link->queue([]);

        $this->factory->open()->repository(Rack::class)->query()->where('bay', '=', new Bay())->get();

        self::assertStringEndsWith(
            'WHERE (`bay_frame_width` IS NULL AND `bay_frame_height` IS NULL AND `bay_slot_width` IS NULL AND `bay_slot_height` IS NULL)',
            $this->link->calls[0]['sql'],
        );
    }

    /**
     * @return iterable<string, array{class-string, Closure(EntityQuery<object>): mixed, string}>
     */
    public static function refusedWholeValues(): iterable
    {
        $whole = ' cannot be compared as a whole: ';

        yield 'an order operator' => [
            Quote::class,
            static fn (EntityQuery $q): mixed => $q->where('price', '>', new Money(1, 'EUR'))->get(),
            Quote::class . '::$price' . $whole . 'an #[Embedded] value is compared with = alone, got ">".',
        ];
        yield 'an inequality' => [
            Site::class,
            static fn (EntityQuery $q): mixed => $q->where('address.pin', '!=', null)->get(),
            Site::class . '::$address.pin' . $whole . 'an #[Embedded] value is compared with = alone, got "!=".',
        ];
        yield 'null for a required property' => [
            Quote::class,
            static fn (EntityQuery $q): mixed => $q->where('price', '=', null)->get(),
            Quote::class . '::$price' . $whole . 'it takes a ' . Money::class . ', got null.',
        ];
        yield 'null for a required property inside a required one' => [
            Site::class,
            static fn (EntityQuery $q): mixed => $q->where('address.geo', '=', null)->get(),
            Site::class . '::$address.geo' . $whole . 'it takes a ' . Geo::class . ', got null.',
        ];
        yield 'another class' => [
            Quote::class,
            static fn (EntityQuery $q): mixed => $q->where('cost', '=', new Email('ada@example.com'))->get(),
            Quote::class . '::$cost' . $whole . 'it takes a ' . Money::class . ', or null, got ' . Email::class . '.',
        ];
        yield 'another class in a list' => [
            Site::class,
            static fn (EntityQuery $q): mixed => $q->whereIn('address.geo', [new Geo(1.0, 2.0), new Money(1, 'EUR')])->get(),
            Site::class . '::$address.geo' . $whole . 'it takes a ' . Geo::class . ', got ' . Money::class . '.',
        ];
        yield 'an all-null value for a nullable property' => [
            Rack::class,
            static fn (EntityQuery $q): mixed => $q->where('spare', '=', new Bay())->get(),
            Rack::class . '::$spare' . $whole . 'it holds an embeddable whose properties are all null, which no row stores for a '
                . 'nullable property; compare null instead.',
        ];
        yield 'an all-null nested value for a nullable property' => [
            Rack::class,
            static fn (EntityQuery $q): mixed => $q->whereIn('bay', [new Bay(new Dimensions(), new Dimensions())])->get(),
            Rack::class . '::$bay.slot' . $whole . 'it holds an embeddable whose properties are all null, which no row stores '
                . 'for a nullable property; compare null instead.',
        ];
    }

    /**
     * @param class-string $class
     * @param Closure(EntityQuery<object>): mixed $query
     */
    #[DataProvider('refusedWholeValues')]
    public function test_a_whole_value_predicate_outside_the_contract_is_refused_before_sql(string $class, Closure $query, string $message): void
    {
        try {
            $query($this->factory->open()->repository($class)->query());
            self::fail('Expected a MappingException.');
        } catch (MappingException $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame([], $this->link->calls);
    }

    /**
     * @return iterable<string, array{Closure(EntityQuery<Quote>): mixed}>
     */
    public static function wholeValues(): iterable
    {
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
                Quote::class . '::$price is an #[Embedded] value of several columns, so no order or cursor can name it as a '
                    . 'whole. Name one of its fields: price.amount, price.currency.',
                $e->getMessage(),
            );
        }

        self::assertSame([], $this->link->calls);
    }
}
