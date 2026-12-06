<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Error;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Orm\Tests\Fixtures\Wallet;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * private(set) and protected(set) properties are mapped like any other:
 * the ORM hydrates and reads them through reflection while outside code
 * cannot write them.
 */
final class AsymmetricVisibilityTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Wallet::class]));
    }

    public function test_a_load_hydrates_private_set_and_protected_set_properties(): void
    {
        $this->link->queue([['id' => 4, 'balance' => 250, 'owner' => 'ada']]);

        $wallet = $this->factory->open()->repository(Wallet::class)->findOrFail(4);

        self::assertSame(4, $wallet->id);
        self::assertSame(250, $wallet->balance);
        self::assertSame('ada', $wallet->owner);
    }

    public function test_outside_code_cannot_write_them(): void
    {
        $wallet = new Wallet(4, 'ada');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Cannot modify private(set) property');

        $wallet->balance = 1_000;
    }

    public function test_an_insert_writes_them(): void
    {
        $manager = $this->factory->open();
        $wallet = new Wallet(4, 'ada');
        $wallet->deposit(30);
        $manager->persist($wallet);

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'INSERT INTO `wallets` (`id`, `balance`, `owner`) VALUES (?, ?, ?)', 'params' => [4, 30, 'ada']]],
            $this->transaction->calls,
        );
    }

    public function test_a_change_through_the_entity_is_tracked_and_written(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['id' => 4, 'balance' => 250, 'owner' => 'ada']]);
        $wallet = $manager->repository(Wallet::class)->findOrFail(4);

        $manager->flush();
        self::assertSame(0, $this->link->begins, 'an unchanged entity writes nothing');

        $wallet->deposit(50);
        $wallet->transferTo('grace');
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `wallets` SET `balance` = ?, `owner` = ? WHERE `id` = ?', 'params' => [300, 'grace', 4]]],
            $this->transaction->calls,
        );

        $manager->flush();
        self::assertSame(1, $this->link->begins, 'the written values are the new snapshot');
    }
}
