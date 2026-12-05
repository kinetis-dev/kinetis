<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Cart;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * A #[Transient] property is never selected, hydrated, written or compared:
 * a loaded entity keeps its default, and changing it alone writes nothing.
 */
final class TransientTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Cart::class]));
    }

    public function test_a_load_selects_no_transient_column_and_keeps_the_defaults(): void
    {
        $this->link->queue([['id' => 3, 'status' => 'open', 'observer' => 'x', 'pending_events' => '[{"name":"stale"}]']]);

        $cart = $this->factory->open()->repository(Cart::class)->findOrFail(3);

        self::assertSame('SELECT `id`, `status` FROM `carts` WHERE `id` = 3 LIMIT 1', $this->link->calls[0]['sql']);
        self::assertSame('open', $cart->status);
        self::assertNull($cart->observer);
        self::assertSame([], $cart->releaseEvents(), 'the constructor never ran, and no column fed the list');
    }

    public function test_an_insert_writes_no_transient_column(): void
    {
        $manager = $this->factory->open();
        $cart = new Cart(5);
        $cart->observer = static fn (): null => null;
        $manager->persist($cart);

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'INSERT INTO `carts` (`id`, `status`) VALUES (?, ?)', 'params' => [5, 'open']]],
            $this->transaction->calls,
        );
        self::assertCount(1, $cart->releaseEvents(), 'the flush leaves the recorded events to the application');
    }

    public function test_changing_only_transient_properties_writes_nothing(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['id' => 3, 'status' => 'open']]);
        $cart = $manager->repository(Cart::class)->findOrFail(3);

        $cart->record('viewed');
        $cart->observer = static fn (): null => null;
        $manager->flush();

        self::assertSame(0, $this->link->begins);
        self::assertSame([], $this->transaction->calls);
    }

    public function test_an_update_writes_no_transient_column(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['id' => 3, 'status' => 'open']]);
        $cart = $manager->repository(Cart::class)->findOrFail(3);

        $cart->checkOut();
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `carts` SET `status` = ? WHERE `id` = ?', 'params' => ['checked_out', 3]]],
            $this->transaction->calls,
        );
        self::assertSame(['checked_out'], array_column($cart->releaseEvents(), 'name'));
    }

    public function test_a_query_cannot_name_a_transient_property(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Cart::class . ' has no mapped property "pendingEvents"');

        $this->factory->open()->repository(Cart::class)->query()->where('pendingEvents', '=', '[]')->get();
    }
}
