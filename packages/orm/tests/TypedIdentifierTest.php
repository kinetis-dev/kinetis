<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Coupon;
use Kinetis\Orm\Tests\Fixtures\Purchase;
use Kinetis\Orm\Tests\Fixtures\PurchaseId;
use Kinetis\Orm\Tests\Fixtures\PurchaseIdConverter;
use Kinetis\Orm\Tests\Fixtures\PurchaseLine;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * An assigned identifier typed as a value object: the identity map, every
 * foreign key and every join row hold the int its converter writes, while
 * the entity and its relationships hold objects.
 */
final class TypedIdentifierTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create(
            $this->link,
            MetadataRegistry::fromClasses([Coupon::class, Purchase::class, PurchaseLine::class]),
        );
    }

    public function test_a_belongs_to_loads_the_target_by_the_stored_key(): void
    {
        $this->link->queue(
            [['id' => 1, 'purchase_id' => '3', 'quantity' => 2], ['id' => 2, 'purchase_id' => 3, 'quantity' => 1]],
            [['id' => '3', 'item' => 'Lamp']],
        );
        $manager = $this->factory->open();

        [$first, $second] = $manager->repository(PurchaseLine::class)->query()->with('purchase')->get();

        self::assertStringEndsWith('WHERE `id` IN (3)', $this->link->calls[1]['sql']);
        self::assertSame($first->purchase, $second->purchase, 'the driver spellings "3" and 3 are one key');
        self::assertEquals(new PurchaseId(3), $first->purchase->id);
        self::assertSame($first->purchase, $manager->repository(Purchase::class)->find(new PurchaseId(3)));
    }

    public function test_a_relationship_predicate_takes_the_typed_identifier_or_its_stored_value(): void
    {
        $this->link->queue([], []);
        $lines = $this->factory->open()->repository(PurchaseLine::class);

        $lines->query()->where('purchase', '=', new PurchaseId(3))->get();
        $lines->query()->where('purchase', '=', 3)->get();

        self::assertStringEndsWith('WHERE `purchase_id` = 3', $this->link->calls[0]['sql']);
        self::assertStringEndsWith('WHERE `purchase_id` = 3', $this->link->calls[1]['sql']);
    }

    public function test_a_foreign_key_the_converter_cannot_read_is_refused(): void
    {
        $this->link->queue([['id' => 1, 'purchase_id' => 'three', 'quantity' => 2]]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(
            PurchaseLine::class . '::$purchase takes a ' . PurchaseId::class . ', or a database value '
            . PurchaseIdConverter::class . '::fromDatabase() reads as one, got string. It maps to table "purchase_lines", column "purchase_id".',
        );

        $this->factory->open()->repository(PurchaseLine::class)->find(1);
    }

    public function test_a_new_graph_writes_the_typed_identifier_as_its_key_everywhere(): void
    {
        $manager = $this->factory->open();
        $purchase = new Purchase(new PurchaseId(3), 'Lamp');
        $manager->persist($purchase);
        $manager->persist(new PurchaseLine(1, $purchase, 2));
        $manager->persist(new Coupon(9, [$purchase]));

        $this->transaction->queue(...array_fill(0, 4, new BufferedSqlResult([], 1, null)));
        $manager->flush();

        self::assertSame(
            [
                ['sql' => 'INSERT INTO `coupons` (`id`) VALUES (9)', 'params' => []],
                ['sql' => 'INSERT INTO `purchases` (`id`, `item`) VALUES (?, ?)', 'params' => [3, 'Lamp']],
                ['sql' => 'INSERT INTO `purchase_lines` (`id`, `purchase_id`, `quantity`) VALUES (1, 3, 2)', 'params' => []],
                ['sql' => 'INSERT INTO `coupon_purchases` (`coupon_id`, `purchase_id`) VALUES (9, 3)', 'params' => []],
            ],
            $this->transaction->calls,
        );
        self::assertSame($purchase, $manager->repository(Purchase::class)->find(3));
    }

    public function test_a_join_collection_loads_its_targets_by_the_stored_key(): void
    {
        $this->link->queue(
            [['id' => 9]],
            [['coupon_id' => 9, 'purchase_id' => '3']],
            [['id' => 3, 'item' => 'Lamp']],
        );

        $coupon = $this->factory->open()->repository(Coupon::class)->query()->with('purchases')->first();

        self::assertInstanceOf(Coupon::class, $coupon);
        self::assertCount(1, $coupon->purchases);
        self::assertEquals(new PurchaseId(3), $coupon->purchases[0]->id);
    }
}
