<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Integration;

use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Coupon;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Purchase;
use Kinetis\Orm\Tests\Fixtures\PurchaseId;
use Kinetis\Orm\Tests\Fixtures\PurchaseLine;
use Kinetis\Orm\Tests\Fixtures\Subscriber;
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\SqlConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A typed identifier and a converted column round-trip through a real
 * server on every driver: written as the converter's scalar, read back
 * through the server's own spelling of it, and joined through foreign keys
 * and a join table that hold that scalar.
 *
 * Gated on MYSQL_HOST and POSTGRES_HOST, like RealBackendTest.
 */
final class ConverterRealBackendTest extends TestCase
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
    public function test_a_typed_identifier_and_a_converted_column_round_trip(string $dialect, string $driver): void
    {
        $factory = $this->factory($dialect, $driver);

        $writer = $factory->open();
        $purchase = new Purchase(new PurchaseId(7), 'Lamp');
        $writer->persist($purchase);
        $writer->persist(new PurchaseLine(1, $purchase, 2));
        $writer->persist(new Coupon(9, [$purchase]));
        $writer->persist(new Subscriber(1, new Email('ada@example.com')));
        $writer->flush();
        $writer->close();

        $link = $this->link;
        self::assertNotNull($link);
        self::assertSame(7, (int) ($link->query('SELECT id FROM purchases')->fetchRow()['id'] ?? 0), 'the column holds the converter\'s int');
        self::assertSame(7, (int) ($link->query('SELECT purchase_id FROM purchase_lines')->fetchRow()['purchase_id'] ?? 0));
        self::assertSame('ada@example.com', $link->query('SELECT email FROM subscribers')->fetchRow()['email'] ?? null);

        $reader = $factory->open();
        $found = $reader->repository(Purchase::class)->findOrFail(new PurchaseId(7));
        self::assertEquals(new PurchaseId(7), $found->id);

        [$line] = $reader->repository(PurchaseLine::class)->query()->with('purchase')->where('purchase', '=', new PurchaseId(7))->get();
        self::assertSame($found, $line->purchase, 'the foreign key resolves through the identity map key');

        $coupon = $reader->repository(Coupon::class)->query()->with('purchases')->first();
        self::assertInstanceOf(Coupon::class, $coupon);
        self::assertSame([$found], $coupon->purchases);

        $subscriber = $reader->repository(Subscriber::class)->query()->where('email', '=', new Email('ada@example.com'))->first();
        self::assertInstanceOf(Subscriber::class, $subscriber);
        self::assertEquals(new Email('ada@example.com'), $subscriber->email);
        self::assertNull($subscriber->backupEmail);

        $subscriber->email = new Email('grace@example.com');
        $reader->flush();
        $reader->close();

        $again = $factory->open()->repository(Subscriber::class)->findOrFail(1);
        self::assertEquals(new Email('grace@example.com'), $again->email);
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

        foreach (['coupon_purchases', 'coupons', 'purchase_lines', 'purchases', 'subscribers'] as $table) {
            $link->execute("DROP TABLE IF EXISTS {$table}");
        }

        $link->execute('CREATE TABLE purchases (id INT PRIMARY KEY, item VARCHAR(64) NOT NULL)');
        $link->execute(
            'CREATE TABLE purchase_lines (id INT PRIMARY KEY, purchase_id INT NOT NULL REFERENCES purchases (id), quantity INT NOT NULL)',
        );
        $link->execute('CREATE TABLE coupons (id INT PRIMARY KEY)');
        $link->execute(
            'CREATE TABLE coupon_purchases (coupon_id INT NOT NULL REFERENCES coupons (id), '
            . 'purchase_id INT NOT NULL REFERENCES purchases (id), PRIMARY KEY (coupon_id, purchase_id))',
        );
        $link->execute('CREATE TABLE subscribers (id INT PRIMARY KEY, email VARCHAR(255) NOT NULL, backup VARCHAR(255) NULL)');

        return OrmFactory::create(
            $link,
            MetadataRegistry::fromClasses([Coupon::class, Purchase::class, PurchaseLine::class, Subscriber::class]),
        );
    }
}
