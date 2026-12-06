<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Exception\InvalidEntityStateException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Contact;
use Kinetis\Orm\Tests\Fixtures\Dimensions;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Money;
use Kinetis\Orm\Tests\Fixtures\Quote;
use Kinetis\Orm\Tests\Fixtures\Shelf;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * A nullable #[Embedded] property is null exactly when all its columns are
 * NULL; a non-nullable one always holds an embeddable.
 */
final class EmbeddedNullTest extends TestCase
{
    private const array QUOTE = [
        'id' => 1,
        'price_amount' => 10,
        'price_currency' => 'EUR',
        'email' => 'ada@example.com',
        'telephone' => null,
        'cost_amount' => null,
        'cost_currency' => null,
        'note' => '',
    ];

    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Quote::class, Shelf::class]));
    }

    public function test_all_null_columns_load_a_nullable_embedded_property_as_null(): void
    {
        $this->link->queue([self::QUOTE]);
        self::assertNull($this->factory->open()->repository(Quote::class)->findOrFail(1)->cost);

        $this->link->queue([['id' => 1, 'size_width' => null, 'size_height' => null, 'box_width' => null, 'box_height' => null]]);
        self::assertNull($this->factory->open()->repository(Shelf::class)->findOrFail(1)->box);
    }

    public function test_all_null_columns_load_a_non_nullable_embedded_property_as_an_embeddable(): void
    {
        $this->link->queue([['id' => 1, 'size_width' => null, 'size_height' => null, 'box_width' => null, 'box_height' => 3]]);
        $shelf = $this->factory->open()->repository(Shelf::class)->findOrFail(1);

        self::assertEquals(new Dimensions(), $shelf->size);
        self::assertEquals(new Dimensions(null, 3), $shelf->box, 'one non-NULL column is enough for an embeddable');
    }

    public function test_a_null_in_a_non_nullable_column_beside_a_value_is_refused(): void
    {
        $this->link->queue([['cost_currency' => 'EUR'] + self::QUOTE]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Quote::class . '::$cost.amount takes an int or its canonical decimal string, got null. It maps to table "quotes", column "cost_amount".');

        $this->factory->open()->repository(Quote::class)->find(1);
    }

    public function test_null_writes_null_to_every_column_and_a_non_nullable_all_null_embeddable_is_written(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new Quote(2, new Money(10, 'EUR'), new Contact(new Email('ada@example.com'))));
        $manager->persist(new Shelf(3, new Dimensions()));

        $this->transaction->queue(new BufferedSqlResult([], 1, null), new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame([2, 10, 'EUR', 'ada@example.com', null, null, null, ''], $this->transaction->calls[0]['params']);
        self::assertSame(
            ['sql' => 'INSERT INTO `shelves` (`id`, `size_width`, `size_height`, `box_width`, `box_height`) VALUES (?, ?, ?, ?, ?)', 'params' => [3, null, null, null, null]],
            $this->transaction->calls[1],
        );
    }

    public function test_assigning_null_writes_null_to_every_column_of_the_embeddable(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['cost_amount' => 7, 'cost_currency' => 'EUR'] + self::QUOTE]);
        $quote = $manager->repository(Quote::class)->findOrFail(1);

        $quote->cost = null;
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `quotes` SET `cost_amount` = ?, `cost_currency` = ? WHERE `id` = ?', 'params' => [null, null, 1]]],
            $this->transaction->calls,
        );
    }

    public function test_an_all_null_embeddable_of_a_nullable_property_is_refused(): void
    {
        $this->expectException(InvalidEntityStateException::class);
        $this->expectExceptionMessage(Shelf::class . '::$box holds an embeddable whose properties are all null.');

        $this->factory->open()->persist(new Shelf(4, new Dimensions(), new Dimensions()));
    }
}
