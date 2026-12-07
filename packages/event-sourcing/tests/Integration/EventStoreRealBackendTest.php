<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Integration;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\OffsetCursor;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\EventSourcing\AggregateVersionConflict;
use Kinetis\EventSourcing\PackageBootstrap;
use Kinetis\EventSourcing\SqlMessageRepository;
use Kinetis\EventSourcing\Tests\Fixtures\Order;
use Kinetis\EventSourcing\Tests\Fixtures\OrderId;
use Kinetis\EventSourcing\Tests\Fixtures\OrderPlaced;
use Kinetis\EventSourcing\Tests\Fixtures\OrderShipped;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingOrderListener;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\TransactionGuard;
use Kinetis\Queue\Exception\UnserializableJobException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use RuntimeException;

use function Kinetis\Async\concurrently;

/**
 * The event store against real MySQL/MariaDB and PostgreSQL servers: what
 * commits, what rolls back, what a racing writer receives, and how streams
 * read back. Gated on MYSQL_HOST and POSTGRES_HOST.
 */
final class EventStoreRealBackendTest extends TestCase
{
    use RealDatabase;

    private const string ORDER_TYPE = 'kinetis.event_sourcing.tests.fixtures.order';

    #[DataProvider('dialects')]
    public function test_a_persisted_aggregate_retrieves_with_its_state_version_and_headers(string $dialect): void
    {
        $link = $this->connect($dialect);
        $id = OrderId::fromString('o-1');
        $order = Order::place($id, 'acme');
        $order->note('fragile');
        $order->ship();

        self::repositories($link, new RecordingOrderListener())->for(Order::class)->persist($order);
        $loaded = self::repositories($link, new RecordingOrderListener())->for(Order::class)->retrieve($id);

        self::assertSame(['acme', true, ['fragile'], 3], [$loaded->customer, $loaded->shipped, $loaded->notes, $loaded->aggregateRootVersion()]);
        $row = $link->query('SELECT aggregate_type, aggregate_root_id, version, payload FROM kinetis_events ORDER BY id LIMIT 1')->fetchRow() ?? [];
        self::assertSame([self::ORDER_TYPE, 'o-1', 1], [$row['aggregate_type'], $row['aggregate_root_id'], (int) $row['version']]);
        $headers = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR)['headers'];
        self::assertSame('kinetis.event_sourcing.tests.fixtures.order_placed', $headers[Header::EVENT_TYPE]);
        self::assertSame(['o-1', 'kinetis.event_sourcing.tests.fixtures.order_id', self::ORDER_TYPE, 1], [
            $headers[Header::AGGREGATE_ROOT_ID],
            $headers[Header::AGGREGATE_ROOT_ID_TYPE],
            $headers[Header::AGGREGATE_ROOT_TYPE],
            $headers[Header::AGGREGATE_ROOT_VERSION],
        ]);
        self::assertArrayHasKey(Header::TIME_OF_RECORDING, $headers);

        $unknown = self::repositories($link, new RecordingOrderListener())->for(Order::class)->retrieve(OrderId::fromString('o-404'));
        self::assertSame(['', 0], [$unknown->customer, $unknown->aggregateRootVersion()]);
    }

    #[DataProvider('dialects')]
    public function test_of_two_fibers_appending_the_same_version_one_commits_and_the_other_conflicts(string $dialect): void
    {
        $link = $this->connect($dialect);
        $id = OrderId::fromString('o-2');
        self::repositories($link, new RecordingOrderListener())->for(Order::class)->persist(Order::place($id, 'acme'));
        $listener = new RecordingOrderListener();
        $repositories = self::repositories($link, $listener);
        $waiting = null;
        $arrived = 0;

        $outcomes = concurrently(array_fill(0, 2, static function () use ($repositories, $id, &$waiting, &$arrived): string|AggregateVersionConflict {
            $orders = $repositories->for(Order::class);
            $order = $orders->retrieve($id);

            // Both writers hold version 1 before either appends.
            if (++$arrived === 2) {
                $waiting?->resume();
            } else {
                $waiting = EventLoop::getSuspension();
                $waiting->suspend();
            }

            $order->ship();

            try {
                $orders->persist($order);

                return 'committed';
            } catch (AggregateVersionConflict $conflict) {
                return $conflict;
            }
        }));

        $conflicts = array_values(array_filter($outcomes, static fn ($outcome): bool => $outcome instanceof AggregateVersionConflict));
        self::assertCount(1, $conflicts, 'exactly one writer loses');
        self::assertContains('committed', $outcomes);
        $previous = $conflicts[0]->getPrevious();
        self::assertInstanceOf(QueryException::class, $previous);
        self::assertTrue($previous->isUniqueViolation());
        self::assertSame(2, self::rowCount($link, 'kinetis_events'));
        self::assertSame(2, self::rowCount($link, 'kinetis_queue_jobs'), "the placed job and the winner's shipped job only");
        self::assertEquals([new OrderShipped('o-2')], $listener->received, 'only the winner dispatched');
    }

    #[DataProvider('dialects')]
    public function test_a_listener_refusing_an_event_rolls_the_append_back(string $dialect): void
    {
        $link = $this->connect($dialect);
        $listener = new RecordingOrderListener();
        $order = Order::place(OrderId::fromString('o-3'), 'acme');
        $order->address('1 Main Street');

        try {
            self::repositories($link, $listener)->for(Order::class)->persist($order);
            self::fail('The queued listener took an event holding a value object.');
        } catch (UnserializableJobException) {
        }

        self::assertSame([0, 0, []], [self::rowCount($link, 'kinetis_events'), self::rowCount($link, 'kinetis_queue_jobs'), $listener->received]);
    }

    #[DataProvider('dialects')]
    public function test_a_throw_after_the_append_on_a_callers_transaction_rolls_everything_back(string $dialect): void
    {
        $link = $this->connect($dialect);
        $listener = new RecordingOrderListener();
        $repositories = self::repositories($link, $listener);

        try {
            new TransactionGuard(new NullLogger())->transaction($link, static function (SqlTransaction $transaction) use ($repositories): void {
                $repositories->for(Order::class, on: $transaction)->persist(Order::place(OrderId::fromString('o-4'), 'acme'));

                throw new RuntimeException('after the append');
            });
            self::fail('The callback did not throw.');
        } catch (RuntimeException $e) {
            self::assertSame('after the append', $e->getMessage());
        }

        self::assertSame([0, 0, []], [self::rowCount($link, 'kinetis_events'), self::rowCount($link, 'kinetis_queue_jobs'), $listener->received]);
    }

    #[DataProvider('dialects')]
    public function test_an_enlisted_job_appears_exactly_when_the_append_commits(string $dialect): void
    {
        $link = $this->connect($dialect);
        $other = $this->connect($dialect, reset: false);
        $listener = new RecordingOrderListener();
        $repositories = self::repositories($link, $listener);

        $transaction = $link->beginTransaction();
        $repositories->for(Order::class, on: $transaction)->persist(Order::place(OrderId::fromString('o-5'), 'acme'));
        self::assertSame([1, 1], [self::rowCount($transaction, 'kinetis_events'), self::rowCount($transaction, 'kinetis_queue_jobs')]);
        self::assertSame([0, 0, []], [self::rowCount($other, 'kinetis_events'), self::rowCount($other, 'kinetis_queue_jobs'), $listener->received]);
        $transaction->commit();

        self::assertSame([1, 1], [self::rowCount($other, 'kinetis_events'), self::rowCount($other, 'kinetis_queue_jobs')]);
        self::assertEquals([new OrderPlaced('o-5', 'acme')], $listener->received, 'the in-process listener ran after the commit');

        $transaction = $link->beginTransaction();
        $repositories->for(Order::class, on: $transaction)->persist(Order::place(OrderId::fromString('o-6'), 'acme'));
        $transaction->rollback();

        self::assertSame([1, 1], [self::rowCount($other, 'kinetis_events'), self::rowCount($other, 'kinetis_queue_jobs')]);
    }

    #[DataProvider('dialects')]
    public function test_streams_longer_than_a_chunk_read_back_in_order_across_chunk_boundaries(string $dialect): void
    {
        $link = $this->connect($dialect);
        $repositories = self::repositories($link, new RecordingOrderListener());
        $exact = self::orderWith('o-chunk', SqlMessageRepository::CHUNK);
        $long = self::orderWith('o-long', 2 * SqlMessageRepository::CHUNK + 1);
        $repositories->for(Order::class)->persist($exact);
        $repositories->for(Order::class)->persist($long);
        $messages = new SqlMessageRepository($link, self::serializer(), self::ORDER_TYPE);

        $read = $messages->retrieveAll(OrderId::fromString('o-long'));
        $versions = array_map(static fn ($message): int => $message->aggregateVersion(), iterator_to_array($read, false));
        self::assertSame(range(1, 2001), $versions);
        self::assertSame(2001, $read->getReturn());

        $read = $messages->retrieveAll(OrderId::fromString('o-chunk'));
        self::assertCount(1000, iterator_to_array($read, false));
        self::assertSame(1000, $read->getReturn(), 'a stream of exactly one chunk');

        $read = $messages->retrieveAllAfterVersion(OrderId::fromString('o-long'), 1000);
        $versions = array_map(static fn ($message): int => $message->aggregateVersion(), iterator_to_array($read, false));
        self::assertSame(range(1001, 2001), $versions);
        self::assertSame(2001, $read->getReturn());

        $read = $messages->retrieveAllAfterVersion(OrderId::fromString('o-long'), 2001);
        self::assertSame([], iterator_to_array($read, false));
        self::assertSame(0, $read->getReturn(), 'nothing read');

        $loaded = $repositories->for(Order::class)->retrieve(OrderId::fromString('o-long'));
        self::assertSame([2001, true], [$loaded->aggregateRootVersion(), $loaded->shipped]);
    }

    #[DataProvider('dialects')]
    public function test_paginate_returns_every_row_once_and_rebuilds_aggregate_ids(string $dialect): void
    {
        $link = $this->connect($dialect);
        $repositories = self::repositories($link, new RecordingOrderListener());
        $repositories->for(Order::class)->persist(self::orderWith('o-a', 4));
        $repositories->for(Order::class)->persist(self::orderWith('o-b', 3));
        $messages = new SqlMessageRepository($link, self::serializer(), self::ORDER_TYPE);
        $cursor = OffsetCursor::fromStart(limit: 3);
        $seen = [];
        $pages = 0;

        do {
            $page = $messages->paginate($cursor);
            $count = 0;

            foreach ($page as $message) {
                $id = $message->aggregateRootId();
                self::assertInstanceOf(OrderId::class, $id);
                $seen[] = $id->toString() . '@' . $message->aggregateVersion();
                ++$count;
            }

            $cursor = $page->getReturn();
            ++$pages;
        } while ($count > 0);

        self::assertSame(['o-a@1', 'o-a@2', 'o-a@3', 'o-a@4', 'o-b@1', 'o-b@2', 'o-b@3'], $seen);
        self::assertSame(4, $pages, 'three pages of rows and an empty one');
    }

    private static function orderWith(string $id, int $events): Order
    {
        $order = Order::place(OrderId::fromString($id), 'acme');

        for ($i = 1; $i < $events; ++$i) {
            $order->ship();
        }

        return $order;
    }

    private static function serializer(): MessageSerializer
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        return $app->get(MessageSerializer::class);
    }
}
