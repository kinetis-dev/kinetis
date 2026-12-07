<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Integration;

use Kinetis\EventSourcing\Tests\Fixtures\Order;
use Kinetis\EventSourcing\Tests\Fixtures\OrderId;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingOrderListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped schema keeps stream identities byte-exact: no collation may
 * merge two aggregate ids that differ by trailing spaces or letter case.
 */
final class StoredIdentityTest extends TestCase
{
    use RealDatabase;

    #[DataProvider('dialects')]
    public function test_ids_differing_by_trailing_space_or_case_are_distinct_streams(string $dialect): void
    {
        $link = $this->connect($dialect);
        $insert = 'INSERT INTO kinetis_events (aggregate_type, aggregate_root_id, version, payload) VALUES (?, ?, ?, ?)';

        foreach (['abc', 'abc ', 'ABC'] as $id) {
            $link->execute($insert, ['acme.order', $id, 1, '{}']);
        }

        foreach (['abc', 'abc ', 'ABC'] as $id) {
            $rows = iterator_to_array($link->execute(
                'SELECT aggregate_root_id FROM kinetis_events WHERE aggregate_type = ? AND aggregate_root_id = ?',
                ['acme.order', $id],
            ), false);

            self::assertSame([$id], array_column($rows, 'aggregate_root_id'), "the stream '{$id}'");
        }
    }

    #[DataProvider('dialects')]
    public function test_the_repository_keeps_ids_differing_by_trailing_space_or_case_apart(string $dialect): void
    {
        $link = $this->connect($dialect);
        $orders = self::repositories($link, new RecordingOrderListener())->for(Order::class);

        foreach (['abc', 'abc ', 'ABC'] as $id) {
            $orders->persist(Order::place(OrderId::fromString($id), "customer of '{$id}'"));
        }

        foreach (['abc', 'abc ', 'ABC'] as $id) {
            $order = $orders->retrieve(OrderId::fromString($id));
            self::assertSame(["customer of '{$id}'", 1], [$order->customer, $order->aggregateRootVersion()]);
        }
    }
}
