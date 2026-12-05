<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use InvalidArgumentException;
use Kinetis\Orm\Exception\MappingException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\EmailConverter;
use Kinetis\Orm\Tests\Fixtures\Newsletter;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Orm\Tests\Fixtures\Subscriber;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A converted property loads through fromDatabase(), writes and snapshots
 * through toDatabase(), and compares on the scalar the column stores.
 */
final class ConverterTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Subscriber::class, Newsletter::class]));
    }

    public function test_a_load_builds_the_value_object_and_null_never_reaches_the_converter(): void
    {
        $this->link->queue([['id' => 1, 'email' => 'ada@example.com', 'backup' => null]]);

        $subscriber = $this->factory->open()->repository(Subscriber::class)->findOrFail(1);

        self::assertEquals(new Email('ada@example.com'), $subscriber->email);
        self::assertNull($subscriber->backupEmail, 'fromDatabase() takes no null, so a null reaching it would throw');
    }

    public function test_a_converter_failure_names_the_column_and_keeps_the_failure_as_previous(): void
    {
        $this->link->queue([['id' => 1, 'email' => 'not-an-address', 'backup' => null]]);

        try {
            $this->factory->open()->repository(Subscriber::class)->find(1);
            self::fail('Expected a MappingException.');
        } catch (MappingException $e) {
            self::assertSame(
                Subscriber::class . '::$email takes a ' . Email::class . ', or a database value ' . EmailConverter::class
                    . '::fromDatabase() reads as one, got string. It maps to table "subscribers", column "email".',
                $e->getMessage(),
            );
            self::assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        }
    }

    public function test_a_converter_returning_another_class_is_refused(): void
    {
        $this->link->queue([['id' => 1, 'sender' => 'ada@example.com']]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Newsletter::class . '::$sender takes a ' . Email::class . ', or a database value');
        $this->expectExceptionMessage('got ' . stdClass::class);

        $this->factory->open()->repository(Newsletter::class)->find(1);
    }

    public function test_an_insert_writes_the_converted_scalar(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new Subscriber(5, new Email('ada@example.com')));

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'INSERT INTO `subscribers` (`id`, `email`, `backup`) VALUES (?, ?, ?)', 'params' => [5, 'ada@example.com', null]]],
            $this->transaction->calls,
        );
    }

    public function test_an_equal_value_object_is_no_change_and_a_different_one_is_written(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['id' => 1, 'email' => 'ada@example.com', 'backup' => null]]);
        $subscriber = $manager->repository(Subscriber::class)->findOrFail(1);

        $subscriber->email = new Email('ada@example.com');
        $manager->flush();
        self::assertSame(0, $this->link->begins, 'another instance with the same stored scalar is no change');

        $subscriber->email = new Email('grace@example.com');
        $subscriber->backupEmail = new Email('ada@example.com');
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `subscribers` SET `email` = ?, `backup` = ? WHERE `id` = ?', 'params' => ['grace@example.com', 'ada@example.com', 1]]],
            $this->transaction->calls,
        );
    }
}
