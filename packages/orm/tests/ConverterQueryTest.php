<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Closure;
use Kinetis\Orm\EntityQuery;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Purchase;
use Kinetis\Orm\Tests\Fixtures\PurchaseId;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\Subscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Predicates, finds and cursors on a converted property take an instance
 * of its class, bound as toDatabase() writes it, or the database value,
 * bound unchanged; anything else is refused before SQL.
 */
final class ConverterQueryTest extends TestCase
{
    private SpyMysqlLink $link;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Subscriber::class, Purchase::class]));
    }

    public function test_where_and_where_in_bind_an_instance_through_the_converter_and_a_scalar_unchanged(): void
    {
        $this->link->queue([], []);
        $subscribers = $this->factory->open()->repository(Subscriber::class);

        $subscribers->query()->where('email', '=', new Email('ada@example.com'))->get();
        $subscribers->query()->whereIn('email', [new Email('ada@example.com'), 'grace@example.com'])->get();

        self::assertSame(['ada@example.com'], $this->link->calls[0]['params']);
        self::assertStringEndsWith('WHERE `email` = ?', $this->link->calls[0]['sql']);
        self::assertSame(['ada@example.com', 'grace@example.com'], $this->link->calls[1]['params']);
    }

    /**
     * @return iterable<string, array{Closure(EntityQuery<Subscriber>): mixed}>
     */
    public static function refused(): iterable
    {
        yield 'another object in where()' => [static fn (EntityQuery $q): mixed => $q->where('email', '=', new stdClass())->get()];
        yield 'an array in whereIn()' => [static fn (EntityQuery $q): mixed => $q->whereIn('email', [['ada@example.com']])->get()];
        yield 'an object cursor on a property without a converter' => [static fn (EntityQuery $q): mixed => $q->cursorPaginate(2, new Email('ada@example.com'), 'id')];
    }

    /** @param Closure(EntityQuery<Subscriber>): mixed $query */
    #[DataProvider('refused')]
    public function test_any_other_value_is_refused_before_sql(Closure $query): void
    {
        try {
            $query($this->factory->open()->repository(Subscriber::class)->query());
            self::fail('Expected a MappingException.');
        } catch (MappingException) {
        }

        self::assertSame([], $this->link->calls);
    }

    public function test_a_cursor_takes_an_instance_or_the_stored_value(): void
    {
        $this->link->queue([], []);
        $subscribers = $this->factory->open()->repository(Subscriber::class);

        $subscribers->query()->cursorPaginate(2, new Email('ada@example.com'), 'email');
        $subscribers->query()->cursorPaginate(2, 'grace@example.com', 'email');

        self::assertSame(['ada@example.com'], $this->link->calls[0]['params']);
        self::assertSame(['grace@example.com'], $this->link->calls[1]['params']);
    }

    public function test_find_takes_a_typed_identifier_or_its_stored_value_and_the_identity_map_answers_both(): void
    {
        $this->link->queue([['id' => '3', 'item' => 'Lamp']]);
        $purchases = $this->factory->open()->repository(Purchase::class);

        $purchase = $purchases->findOrFail(new PurchaseId(3));

        self::assertSame('SELECT `id`, `item` FROM `purchases` WHERE `id` = 3 LIMIT 1', $this->link->calls[0]['sql']);
        self::assertEquals(new PurchaseId(3), $purchase->id);
        self::assertSame($purchase, $purchases->find(3));
        self::assertSame($purchase, $purchases->find('3'));
        self::assertSame($purchase, $purchases->find(new PurchaseId(3)));
        self::assertCount(1, $this->link->calls, 'every later find is answered by the identity map');
    }

    public function test_find_refuses_an_object_of_another_class(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Purchase::class . '::$id takes a ' . PurchaseId::class);

        $this->factory->open()->repository(Purchase::class)->find(new stdClass());
    }
}
