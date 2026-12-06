<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Integration;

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
use Kinetis\Orm\Tests\Fixtures\Shelf;
use Kinetis\Orm\Tests\Fixtures\Site;
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\SqlConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Embeddables round-trip through a real server on every driver: written to
 * their prefixed columns, read back through the server's own spelling of
 * each value, and updated column by column, nested ones included. A
 * nullable one is null exactly when all its columns are NULL, at any depth.
 *
 * Gated on MYSQL_HOST and POSTGRES_HOST, like RealBackendTest.
 */
final class EmbeddedRealBackendTest extends TestCase
{
    private null|MysqlLink|PostgresLink $link = null;

    protected function tearDown(): void
    {
        $this->link?->close();
        $this->link = null;
    }

    /** @return iterable<string, array{'mysql'|'pgsql', 'native'|'pdo'}> */
    public static function drivers(): iterable
    {
        yield 'MySQL family, native' => ['mysql', 'native'];
        yield 'MySQL family, PDO' => ['mysql', 'pdo'];
        yield 'PostgreSQL, native' => ['pgsql', 'native'];
        yield 'PostgreSQL, PDO' => ['pgsql', 'pdo'];
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('drivers')]
    public function test_embeddables_round_trip_and_update_column_by_column(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $writer->persist(new Quote(1, new Money(1250, 'EUR'), new Contact(new Email('ada@example.com')), new Money(900, 'EUR'), 'first'));
        $writer->flush();
        $writer->close();

        $link = $this->link;
        self::assertNotNull($link);
        $row = $link->query('SELECT price_amount, price_currency, email, telephone, cost_amount FROM quotes')->fetchRow();
        self::assertSame([1250, 'EUR', 'ada@example.com', null, 900], [
            (int) ($row['price_amount'] ?? 0),
            $row['price_currency'] ?? null,
            $row['email'] ?? null,
            $row['telephone'] ?? null,
            (int) ($row['cost_amount'] ?? 0),
        ]);

        $reader = $factory->open();
        $quote = $reader->repository(Quote::class)->findOrFail(1);
        self::assertEquals(new Money(1250, 'EUR'), $quote->price);
        self::assertEquals(new Contact(new Email('ada@example.com')), $quote->contact);
        self::assertEquals(new Money(900, 'EUR'), $quote->cost);

        $quote->price = new Money(1300, 'EUR');
        $quote->contact->phone = '555';
        $reader->flush();
        $reader->close();

        $again = $factory->open()->repository(Quote::class)->findOrFail(1);
        self::assertEquals(new Money(1300, 'EUR'), $again->price);
        self::assertEquals(new Contact(new Email('ada@example.com'), '555'), $again->contact);
        self::assertEquals(new Money(900, 'EUR'), $again->cost);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('drivers')]
    public function test_a_nullable_embeddable_is_null_exactly_when_all_its_columns_are_null(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $writer->persist(new Quote(1, new Money(10, 'EUR'), new Contact(new Email('ada@example.com'))));
        $writer->persist(new Shelf(2, new Dimensions()));
        $writer->flush();
        $writer->close();

        $reader = $factory->open();
        $quote = $reader->repository(Quote::class)->findOrFail(1);
        $shelf = $reader->repository(Shelf::class)->findOrFail(2);
        self::assertNull($quote->cost);
        self::assertNull($shelf->box);
        self::assertEquals(new Dimensions(), $shelf->size, 'a non-nullable embeddable loads even when all its columns are NULL');

        $quote->cost = new Money(5, 'EUR');
        $shelf->box = new Dimensions(null, 4);
        $reader->flush();
        $reader->close();

        $again = $factory->open();
        $quote = $again->repository(Quote::class)->findOrFail(1);
        $shelf = $again->repository(Shelf::class)->findOrFail(2);
        self::assertEquals(new Money(5, 'EUR'), $quote->cost);
        self::assertEquals(new Dimensions(null, 4), $shelf->box);

        $quote->cost = null;
        $shelf->box = null;
        $again->flush();
        $again->close();

        $last = $factory->open();
        self::assertNull($last->repository(Quote::class)->findOrFail(1)->cost);
        self::assertNull($last->repository(Shelf::class)->findOrFail(2)->box);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('drivers')]
    public function test_nested_embeddables_round_trip_and_each_nullable_level_is_null_exactly_when_its_columns_are(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $writer->persist(new Site(1, new Address('Main St', new Geo(52.5, 13.25), new Geo(1.5, 2.5)), new Address('Box 7', new Geo(48.0, 11.5))));
        $writer->persist(new Rack(2));
        $writer->persist(new Rack(3, new Bay(new Dimensions(1)), new Bay(new Dimensions(), new Dimensions(null, 3))));
        $writer->flush();
        $writer->close();

        $link = $this->link;
        self::assertNotNull($link);
        $row = $link->query('SELECT address_geo_lng, address_at_lat, mailing_street, mailing_at_lat FROM sites')->fetchRow();
        self::assertSame([13.25, 1.5, 'Box 7', null], [
            (float) ($row['address_geo_lng'] ?? 0),
            (float) ($row['address_at_lat'] ?? 0),
            $row['mailing_street'] ?? null,
            $row['mailing_at_lat'] ?? null,
        ]);

        $reader = $factory->open();
        $site = $reader->repository(Site::class)->findOrFail(1);
        $empty = $reader->repository(Rack::class)->findOrFail(2);
        $deep = $reader->repository(Rack::class)->findOrFail(3);
        self::assertEquals(new Address('Main St', new Geo(52.5, 13.25), new Geo(1.5, 2.5)), $site->address);
        self::assertEquals(new Address('Box 7', new Geo(48.0, 11.5)), $site->mailing);
        self::assertEquals(new Bay(), $empty->bay, 'a required level loads even when every column under it is NULL');
        self::assertNull($empty->spare);
        self::assertEquals(new Bay(new Dimensions(1)), $deep->bay);
        self::assertEquals(new Bay(new Dimensions(), new Dimensions(null, 3)), $deep->spare, 'one nested column loads every level above it');

        $site->address->geo = new Geo(52.5, 13.5);
        $site->mailing = null;
        $deep->spare = null;
        $reader->flush();
        $reader->close();

        $again = $factory->open();
        self::assertEquals(new Address('Main St', new Geo(52.5, 13.5), new Geo(1.5, 2.5)), $again->repository(Site::class)->findOrFail(1)->address);
        self::assertNull($again->repository(Site::class)->findOrFail(1)->mailing);
        self::assertNull($again->repository(Rack::class)->findOrFail(3)->spare);
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('drivers')]
    public function test_field_paths_filter_order_and_page_on_their_columns(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $contact = static fn (): Contact => new Contact(new Email('ada@example.com'));
        $writer->persist(new Quote(1, new Money(300, 'EUR'), $contact(), new Money(1, 'EUR')));
        $writer->persist(new Quote(2, new Money(100, 'EUR'), $contact()));
        $writer->persist(new Quote(3, new Money(200, 'USD'), $contact()));
        $writer->flush();
        $writer->close();

        $quotes = $factory->open()->repository(Quote::class);
        $ids = static fn (array $quotes): array => array_map(static fn (Quote $quote): int => $quote->id, $quotes);

        self::assertSame([1, 2], $ids($quotes->query()->where('price.currency', '=', 'EUR')->orderBy('price.amount', 'DESC')->get()));
        self::assertSame([2, 3], $ids($quotes->query()->where('cost.amount', '=', null)->orderBy('price.amount')->get()));
        self::assertSame([3], $ids($quotes->query()->whereIn('price.amount', [200, 999])->get()));

        $page = $quotes->query()->cursorPaginate(2, '100', 'price.amount');
        self::assertSame([3, 1], $ids($page->data));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    #[DataProvider('drivers')]
    public function test_whole_values_filter_column_by_column(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $contact = static fn (): Contact => new Contact(new Email('ada@example.com'));
        $writer->persist(new Quote(1, new Money(300, 'EUR'), $contact(), new Money(1, 'EUR')));
        $writer->persist(new Quote(2, new Money(100, 'EUR'), new Contact(new Email('ada@example.com'), '555')));
        $writer->persist(new Quote(3, new Money(200, 'USD'), $contact()));
        $writer->persist(new Site(1, new Address('Main St', new Geo(1.5, 2.5))));
        $writer->persist(new Site(2, new Address('Main St', new Geo(3.5, 4.5), new Geo(1.5, 2.5)), new Address('Box 7', new Geo(1.5, 2.5))));
        $writer->persist(new Rack(1));
        $writer->persist(new Rack(2, new Bay(new Dimensions(1))));
        $writer->flush();
        $writer->close();

        $manager = $factory->open();
        $quotes = $manager->repository(Quote::class);
        $sites = $manager->repository(Site::class);
        $ids = static fn (array $entities): array => array_map(static fn (object $entity): int => $entity->id, $entities);

        self::assertSame([2], $ids($quotes->query()->where('price', '=', new Money(100, 'EUR'))->get()));
        self::assertSame([2, 3], $ids($quotes->query()->where('cost', '=', null)->orderBy('id')->get()));
        self::assertSame([1, 3], $ids($quotes->query()->whereIn('price', [new Money(300, 'EUR'), new Money(200, 'USD'), new Money(200, 'EUR')])->orderBy('id')->get()));
        self::assertSame([1, 3], $ids($quotes->query()->where('contact', '=', $contact())->orderBy('id')->get()), 'a null field compares as IS NULL');
        self::assertSame([], $quotes->query()->whereIn('price', [])->get());

        self::assertSame([2], $ids($sites->query()->where('address.geo', '=', new Geo(3.5, 4.5))->get()));
        self::assertSame([1], $ids($sites->query()->where('address', '=', new Address('Main St', new Geo(1.5, 2.5)))->get()));
        self::assertSame([1], $ids($sites->query()->where('mailing', '=', null)->get()));
        self::assertSame([1, 2], $ids($sites->query()->whereIn('mailing.geo', [null, new Geo(1.5, 2.5)])->orderBy('id')->get()));
        self::assertSame([1], $ids($manager->repository(Rack::class)->query()->where('bay', '=', new Bay())->get()));
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     * @param 'native'|'pdo' $driver
     */
    private function factory(string $dialect, string $driver): OrmFactory
    {
        $prefix = $dialect === 'mysql' ? 'MYSQL' : 'POSTGRES';
        $host = getenv("{$prefix}_HOST");

        if ($host === false) {
            self::markTestSkipped("{$prefix}_HOST is not set — real-backend tests are environment-gated.");
        }

        $extension = match ([$dialect, $driver]) {
            ['mysql', 'native'] => 'mysqli',
            ['mysql', 'pdo'] => 'pdo_mysql',
            ['pgsql', 'native'] => 'pgsql',
            ['pgsql', 'pdo'] => 'pdo_pgsql',
        };

        if (!extension_loaded($extension)) {
            self::markTestSkipped("ext-{$extension} is not loaded.");
        }

        $link = $this->link = SqlConnectionFactory::create(new ConnectionDefinition(
            dialect: $dialect,
            host: $host,
            database: getenv("{$prefix}_DATABASE") ?: 'testdb',
            user: getenv("{$prefix}_USER") ?: 'testuser',
            password: getenv("{$prefix}_PASSWORD") ?: 'testpass',
            port: (int) (getenv("{$prefix}_PORT") ?: ($dialect === 'mysql' ? 3306 : 5432)),
            driver: $driver,
        ));

        $link->execute('DROP TABLE IF EXISTS quotes');
        $link->execute('DROP TABLE IF EXISTS shelves');
        $link->execute('DROP TABLE IF EXISTS sites');
        $link->execute('DROP TABLE IF EXISTS racks');
        $link->execute(
            'CREATE TABLE sites (id INT PRIMARY KEY, address_street VARCHAR(100) NOT NULL, address_geo_lat DOUBLE PRECISION NOT NULL, '
            . 'address_geo_lng DOUBLE PRECISION NOT NULL, address_at_lat DOUBLE PRECISION NULL, address_at_lng DOUBLE PRECISION NULL, '
            . 'mailing_street VARCHAR(100) NULL, mailing_geo_lat DOUBLE PRECISION NULL, mailing_geo_lng DOUBLE PRECISION NULL, '
            . 'mailing_at_lat DOUBLE PRECISION NULL, mailing_at_lng DOUBLE PRECISION NULL)',
        );
        $link->execute(
            'CREATE TABLE racks (id INT PRIMARY KEY, bay_frame_width INT NULL, bay_frame_height INT NULL, bay_slot_width INT NULL, '
            . 'bay_slot_height INT NULL, spare_frame_width INT NULL, spare_frame_height INT NULL, spare_slot_width INT NULL, '
            . 'spare_slot_height INT NULL)',
        );
        $link->execute('CREATE TABLE shelves (id INT PRIMARY KEY, size_width INT NULL, size_height INT NULL, box_width INT NULL, box_height INT NULL)');
        $link->execute(
            'CREATE TABLE quotes (id INT PRIMARY KEY, price_amount INT NOT NULL, price_currency VARCHAR(3) NOT NULL, '
            . 'email VARCHAR(255) NOT NULL, telephone VARCHAR(40) NULL, cost_amount INT NULL, cost_currency VARCHAR(3) NULL, '
            . 'note VARCHAR(100) NOT NULL)',
        );

        return OrmFactory::create($link, MetadataRegistry::fromClasses([Quote::class, Shelf::class, Site::class, Rack::class]));
    }
}
