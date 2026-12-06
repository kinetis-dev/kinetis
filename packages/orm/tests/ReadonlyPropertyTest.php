<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use DateTimeImmutable;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\Tests\Fixtures\AuditRecord;
use Kinetis\Orm\Tests\Fixtures\Email;
use Kinetis\Orm\Tests\Fixtures\Receipt;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

/**
 * A readonly column is written once, by hydration or by the constructor,
 * so no flush writes it again.
 */
final class ReadonlyPropertyTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Receipt::class, AuditRecord::class]));
    }

    public function test_a_loaded_readonly_column_hydrates_and_an_update_writes_only_the_mutable_column(): void
    {
        $manager = $this->factory->open();
        $this->link->queue([['id' => 3, 'number' => 'R-3', 'payer' => 'ada@example.com', 'note' => 'paid']]);
        $receipt = $manager->repository(Receipt::class)->findOrFail(3);

        self::assertSame('R-3', $receipt->number);
        self::assertEquals(new Email('ada@example.com'), $receipt->payer);

        $receipt->note = 'refunded';
        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [['sql' => 'UPDATE `receipts` SET `note` = ? WHERE `id` = ?', 'params' => ['refunded', 3]]],
            $this->transaction->calls,
        );
    }

    public function test_an_insert_writes_readonly_columns_and_assigns_the_mutable_generated_identifier(): void
    {
        $manager = $this->factory->open();
        $receipt = new Receipt('R-9', new Email('ada@example.com'), 'paid');
        $manager->persist($receipt);

        $this->transaction->queue(new BufferedSqlResult([], 1, null, 9));
        $manager->flush();

        self::assertSame(9, $receipt->id);
        self::assertSame(
            [['sql' => 'INSERT INTO `receipts` (`number`, `payer`, `note`) VALUES (?, ?, ?)', 'params' => ['R-9', 'ada@example.com', 'paid']]],
            $this->transaction->calls,
        );
    }

    public function test_a_readonly_class_inserts_and_a_loaded_one_flushes_nothing(): void
    {
        $manager = $this->factory->open();
        $manager->persist(new AuditRecord('a-1', 'created', new Email('ada@example.com'), new DateTimeImmutable('2026-03-04 05:06:07')));

        $this->transaction->queue(new BufferedSqlResult([], 1, null));
        $manager->flush();

        self::assertSame(
            [[
                'sql' => 'INSERT INTO `audit_records` (`id`, `action`, `actor`, `recorded_at`) VALUES (?, ?, ?, ?)',
                'params' => ['a-1', 'created', 'ada@example.com', '2026-03-04 05:06:07.000000'],
            ]],
            $this->transaction->calls,
        );

        $this->link->queue([['id' => 'a-2', 'action' => 'deleted', 'actor' => 'grace@example.com', 'recorded_at' => '2026-03-05 00:00:00']]);
        $record = $manager->repository(AuditRecord::class)->findOrFail('a-2');
        $begins = $this->link->begins;
        $manager->flush();

        self::assertSame('deleted', $record->action);
        self::assertEquals(new Email('grace@example.com'), $record->actor);
        self::assertSame($begins, $this->link->begins, 'a loaded readonly entity has nothing to write');
    }
}
