<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Exception\InvalidEntityStateException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Address;
use Kinetis\Orm\Tests\Fixtures\Bay;
use Kinetis\Orm\Tests\Fixtures\Dimensions;
use Kinetis\Orm\Tests\Fixtures\Geo;
use Kinetis\Orm\Tests\Fixtures\Rack;
use Kinetis\Orm\Tests\Fixtures\Site;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * At any depth, a nullable #[Embedded] property is null exactly when every
 * column under it is NULL, and a non-nullable one holds an object whenever
 * the property enclosing it does.
 */
final class EmbeddedNestedNullTest extends TestCase
{
    private const array RACK = [
        'id' => 1,
        'bay_frame_width' => null,
        'bay_frame_height' => null,
        'bay_slot_width' => null,
        'bay_slot_height' => null,
        'spare_frame_width' => null,
        'spare_frame_height' => null,
        'spare_slot_width' => null,
        'spare_slot_height' => null,
    ];

    private const array SITE = [
        'id' => 1,
        'address_street' => 'Main St',
        'address_geo_lat' => 1.5,
        'address_geo_lng' => 2.5,
        'address_at_lat' => null,
        'address_at_lng' => null,
        'mailing_street' => null,
        'mailing_geo_lat' => null,
        'mailing_geo_lng' => null,
        'mailing_at_lat' => null,
        'mailing_at_lng' => null,
    ];

    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Rack::class, Site::class]));
    }

    public function test_an_all_null_row_loads_each_nullable_level_as_null_and_each_required_one_as_an_object(): void
    {
        $this->link->queue([self::RACK]);
        $rack = $this->factory->open()->repository(Rack::class)->findOrFail(1);

        self::assertEquals(new Bay(new Dimensions(), null), $rack->bay, 'a required level holds an object, a nullable level inside it null');
        self::assertNull($rack->spare);
    }

    public function test_one_column_deep_inside_a_nullable_level_loads_every_level_above_it(): void
    {
        $this->link->queue([['spare_slot_height' => 3] + self::RACK]);
        $rack = $this->factory->open()->repository(Rack::class)->findOrFail(1);

        self::assertEquals(new Bay(new Dimensions(), new Dimensions(null, 3)), $rack->spare);
    }

    public function test_a_nullable_level_holding_a_required_one_loads_as_null_when_all_its_columns_are_null(): void
    {
        $this->link->queue([self::SITE]);
        $site = $this->factory->open()->repository(Site::class)->findOrFail(1);

        self::assertEquals(new Address('Main St', new Geo(1.5, 2.5)), $site->address, 'a nullable level inside a required one is null');
        self::assertNull($site->mailing);
    }

    public function test_a_required_level_inside_a_loaded_nullable_one_needs_its_columns(): void
    {
        $this->link->queue([['mailing_street' => 'Box 7'] + self::SITE]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(
            Site::class . '::$mailing.geo.lat takes a finite int, float or numeric string, got null. It maps to table "sites", column "mailing_geo_lat".',
        );

        $this->factory->open()->repository(Site::class)->find(1);
    }

    public function test_a_nested_column_alone_loads_a_nullable_level_whose_own_columns_must_then_hold_values(): void
    {
        $this->link->queue([['mailing_at_lat' => 9.0, 'mailing_at_lng' => 9.0] + self::SITE]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Site::class . '::$mailing.street takes a string, got null.');

        $this->factory->open()->repository(Site::class)->find(1);
    }

    public function test_a_required_level_whose_columns_are_all_null_is_written(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new Rack(2, new Bay(), new Bay(new Dimensions(), new Dimensions(4))));

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame([2, null, null, null, null, null, null, 4, null], $this->transaction->calls[0]['params']);
    }

    public function test_assigning_null_to_an_enclosing_level_writes_null_to_every_column_under_it(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['spare_frame_width' => 1, 'spare_slot_height' => 3] + self::RACK]);
        $rack = $manager->repository(Rack::class)->findOrFail(1);

        $rack->spare = null;
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [[
                'sql' => 'UPDATE `racks` SET `spare_frame_width` = ?, `spare_slot_height` = ? WHERE `id` = ?',
                'params' => [null, null, 1],
            ]],
            $this->transaction->calls,
        );
    }

    public function test_a_nullable_level_whose_properties_are_all_null_through_its_nested_ones_is_refused(): void
    {
        $this->expectException(InvalidEntityStateException::class);
        $this->expectExceptionMessage(Rack::class . '::$spare holds an embeddable whose properties are all null.');

        $this->factory->open()->persist(new Rack(3, new Bay(), new Bay()));
    }

    public function test_a_nested_nullable_level_whose_properties_are_all_null_is_refused(): void
    {
        $this->expectException(InvalidEntityStateException::class);
        $this->expectExceptionMessage(Rack::class . '::$bay.slot holds an embeddable whose properties are all null.');

        $this->factory->open()->persist(new Rack(4, new Bay(new Dimensions(), new Dimensions())));
    }
}
