<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Address;
use Kinetis\Orm\Tests\Fixtures\Geo;
use Kinetis\Orm\Tests\Fixtures\Site;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * An embeddable nested in another loads from its chained columns into a
 * new object inside the enclosing one, and is written and compared column
 * by column like any other.
 */
final class EmbeddedNestingTest extends TestCase
{
    private const array ROW = [
        'id' => 1,
        'address_street' => 'Main St',
        'address_geo_lat' => '52.5',
        'address_geo_lng' => 13.4,
        'address_at_lat' => 1.5,
        'address_at_lng' => 2.5,
        'mailing_street' => 'Box 7',
        'mailing_geo_lat' => 48.1,
        'mailing_geo_lng' => 11.6,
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
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Site::class]));
    }

    public function test_a_load_builds_each_nested_embeddable_inside_its_enclosing_one(): void
    {
        $this->link->queue([self::ROW]);
        $site = $this->factory->open()->repository(Site::class)->findOrFail(1);

        self::assertEquals(new Address('Main St', new Geo(52.5, 13.4), new Geo(1.5, 2.5)), $site->address);
        self::assertEquals(new Address('Box 7', new Geo(48.1, 11.6)), $site->mailing);
        self::assertStringContainsString(
            '`id`, `address_street`, `address_geo_lat`, `address_geo_lng`, `address_at_lat`, `address_at_lng`, `mailing_street`, '
                . '`mailing_geo_lat`, `mailing_geo_lng`, `mailing_at_lat`, `mailing_at_lng`',
            $this->link->calls[0]['sql'],
        );

        $this->link->queue([self::ROW]);
        $again = $this->factory->open()->repository(Site::class)->findOrFail(1);

        self::assertNotSame($site->address->geo, $again->address->geo, 'every load holds its own nested embeddable');
    }

    public function test_an_insert_writes_every_chained_column_in_declaration_order(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new Site(2, new Address('Main St', new Geo(1.0, 2.0), new Geo(3.0, 4.0))));

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [[
                'sql' => 'INSERT INTO `sites` (`id`, `address_street`, `address_geo_lat`, `address_geo_lng`, `address_at_lat`, '
                    . '`address_at_lng`, `mailing_street`, `mailing_geo_lat`, `mailing_geo_lng`, `mailing_at_lat`, `mailing_at_lng`) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'params' => [2, 'Main St', 1.0, 2.0, 3.0, 4.0, null, null, null, null, null],
            ]],
            $this->transaction->calls,
        );
    }

    public function test_an_update_writes_only_the_nested_columns_that_changed(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([self::ROW]);
        $site = $manager->repository(Site::class)->findOrFail(1);

        $site->address->geo = new Geo(52.5, 13.5);
        $site->address->pin = null;
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [[
                'sql' => 'UPDATE `sites` SET `address_geo_lng` = ?, `address_at_lat` = ?, `address_at_lng` = ? WHERE `id` = ?',
                'params' => [13.5, null, null, 1],
            ]],
            $this->transaction->calls,
        );
    }

    public function test_an_equal_nested_embeddable_is_no_change(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([self::ROW]);
        $site = $manager->repository(Site::class)->findOrFail(1);

        $site->address = new Address('Main St', new Geo(52.5, 13.4), new Geo(1.5, 2.5));
        $manager->flush();

        self::assertSame(0, $this->link->begins);
    }
}
