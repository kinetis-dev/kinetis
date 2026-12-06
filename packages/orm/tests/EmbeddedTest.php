<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Exception\InvalidEntityStateException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Contact;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\EmailConverter;
use Kinetis\Orm\Tests\Fixtures\Money;
use Kinetis\Orm\Tests\Fixtures\Quote;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * An embeddable loads from its prefixed columns into a new object, writes
 * them on insert, and each of its columns is compared and updated on its
 * own.
 */
final class EmbeddedTest extends TestCase
{
    private const array ROW = [
        'id' => 1,
        'price_amount' => '1250',
        'price_currency' => 'EUR',
        'email' => 'ada@example.com',
        'telephone' => null,
        'cost_amount' => 900,
        'cost_currency' => 'EUR',
        'note' => 'first',
    ];

    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Quote::class]));
    }

    public function test_a_load_builds_each_embeddable_from_its_columns_into_a_new_object(): void
    {
        $this->link->queue([self::ROW]);
        $quote = $this->factory->open()->repository(Quote::class)->findOrFail(1);

        self::assertEquals(new Money(1250, 'EUR'), $quote->price);
        self::assertEquals(new Contact(new Email('ada@example.com')), $quote->contact);
        self::assertEquals(new Money(900, 'EUR'), $quote->cost);
        self::assertStringContainsString(
            '`id`, `price_amount`, `price_currency`, `email`, `telephone`, `cost_amount`, `cost_currency`, `note`',
            $this->link->calls[0]['sql'],
        );

        $this->link->queue([self::ROW]);
        $again = $this->factory->open()->repository(Quote::class)->findOrFail(1);

        self::assertNotSame($quote->price, $again->price, 'every load holds its own embeddable');
        self::assertNotSame($quote->contact, $again->contact);
    }

    public function test_an_insert_writes_every_embeddable_column_in_declaration_order(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new Quote(2, new Money(10, 'USD'), new Contact(new Email('ada@example.com'), '555'), new Money(7, 'USD'), 'n'));

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [[
                'sql' => 'INSERT INTO `quotes` (`id`, `price_amount`, `price_currency`, `email`, `telephone`, `cost_amount`, '
                    . '`cost_currency`, `note`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'params' => [2, 10, 'USD', 'ada@example.com', '555', 7, 'USD', 'n'],
            ]],
            $this->transaction->calls,
        );
    }

    public function test_an_update_writes_only_the_embeddable_columns_that_changed(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([self::ROW]);
        $quote = $manager->repository(Quote::class)->findOrFail(1);

        $quote->price = new Money(1250, 'USD');
        $quote->contact->phone = '555';
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `quotes` SET `price_currency` = ?, `telephone` = ? WHERE `id` = ?', 'params' => ['USD', '555', 1]]],
            $this->transaction->calls,
        );
    }

    public function test_an_equal_embeddable_is_no_change(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([self::ROW]);
        $quote = $manager->repository(Quote::class)->findOrFail(1);

        $quote->price = new Money(1250, 'EUR');
        $quote->cost = new Money(900, 'EUR');
        $manager->flush();

        self::assertSame(0, $this->link->begins, 'another instance holding the same column values writes nothing');
    }

    public function test_a_leaf_value_its_converter_refuses_names_the_embedded_path_and_column(): void
    {
        $this->link->queue([['email' => 'not-an-address'] + self::ROW]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(
            Quote::class . '::$contact.email takes a ' . Email::class . ', or a database value ' . EmailConverter::class
                . '::fromDatabase() reads as one, got string. It maps to table "quotes", column "email".',
        );

        $this->factory->open()->repository(Quote::class)->find(1);
    }

    public function test_an_uninitialized_embedded_property_is_refused(): void
    {
        $quote = new ReflectionClass(Quote::class)->newInstanceWithoutConstructor();
        $quote->id = 3;

        $this->expectException(InvalidEntityStateException::class);
        $this->expectExceptionMessage(Quote::class . '::$price is not initialized.');

        $this->factory->open()->persist($quote);
    }
}
