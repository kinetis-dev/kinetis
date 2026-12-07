<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Integration;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializerSupportingObjectMapperAndSerializablePayload;
use EventSauce\EventSourcing\Upcasting\UpcastingMessageSerializer;
use Kinetis\Container\AppScope;
use Kinetis\EventSourcing\AggregateRepositories;
use Kinetis\EventSourcing\AggregateVersionConflict;
use Kinetis\EventSourcing\Tests\Fixtures\ClientRenamedToCustomer;
use Kinetis\EventSourcing\Tests\Fixtures\Order;
use Kinetis\EventSourcing\Tests\Fixtures\OrderId;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingOrderListener;
use Kinetis\EventSourcing\Tests\Fixtures\Shipment;
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\SessionTransaction;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\Exception\TransactionAbortedException;
use Kinetis\Persistence\TransactionGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Aggregates inside an ORM session and a TransactionGuard callback, a
 * conflict swallowed inside the transaction, and an upcasting serializer
 * an application binds. Gated on MYSQL_HOST and POSTGRES_HOST.
 */
final class SessionRealBackendTest extends TestCase
{
    use RealDatabase;

    #[DataProvider('dialects')]
    public function test_an_orm_session_commits_or_rolls_back_entity_rows_and_events_together(string $dialect): void
    {
        $link = $this->connect($dialect);
        $repositories = self::repositories($link, new RecordingOrderListener());
        $repositories->for(Order::class)->persist(Order::place(OrderId::fromString('o-7'), 'acme'));
        $orm = self::orm($link);

        $orm->transaction(static function (EntityManager $entities, SessionTransaction $tx) use ($repositories): void {
            $orders = $repositories->for(Order::class, on: $tx);
            $order = $orders->retrieve(OrderId::fromString('o-7'));
            $order->ship();
            $orders->persist($order);
            $entities->persist(Shipment::of('o-7', 'acme-post'));
            $entities->flush();
        });

        self::assertSame([2, 1, 2], self::counts($link));
        self::assertTrue($repositories->for(Order::class)->retrieve(OrderId::fromString('o-7'))->shipped);

        try {
            $orm->transaction(static function (EntityManager $entities, SessionTransaction $tx) use ($repositories): void {
                $repositories->for(Order::class, on: $tx)->persist(Order::place(OrderId::fromString('o-8'), 'acme'));
                $entities->persist(Shipment::of('o-8', 'acme-post'));
                $entities->flush();

                throw new RuntimeException('after the flush');
            });
            self::fail('The session callback did not throw.');
        } catch (RuntimeException $e) {
            self::assertSame('after the flush', $e->getMessage());
        }

        self::assertSame([2, 1, 2], self::counts($link), 'the rolled-back session left nothing');
    }

    /**
     * PostgreSQL aborts the transaction at the refused INSERT, so a conflict
     * caught inside the callback surfaces at COMMIT and nothing commits.
     * MySQL and MariaDB refuse only the statement: the rest commits.
     */
    #[DataProvider('dialects')]
    public function test_a_conflict_swallowed_inside_an_orm_session(string $dialect): void
    {
        $link = $this->connect($dialect);
        $repositories = self::repositories($link, new RecordingOrderListener());
        $stale = self::staleOrder($repositories);
        $before = self::counts($link);

        $outcome = self::outcome(static fn () => self::orm($link)->transaction(
            static function (EntityManager $entities, SessionTransaction $tx) use ($repositories, $stale): void {
                $entities->persist(Shipment::of('o-9', 'acme-post'));
                $entities->flush();
                self::appendSwallowingTheConflict($repositories, $tx, $stale);
            },
        ));

        $this->assertSwallowedConflictOutcome($dialect, $link, $before, $outcome, shipments: 1);
    }

    #[DataProvider('dialects')]
    public function test_a_conflict_swallowed_inside_a_transaction_guard_callback(string $dialect): void
    {
        $link = $this->connect($dialect);
        $repositories = self::repositories($link, new RecordingOrderListener());
        $stale = self::staleOrder($repositories);
        $before = self::counts($link);

        $outcome = self::outcome(static fn () => new TransactionGuard(new NullLogger())->transaction(
            $link,
            static function (SqlTransaction $tx) use ($repositories, $stale): void {
                self::appendSwallowingTheConflict($repositories, $tx, $stale);
            },
        ));

        $this->assertSwallowedConflictOutcome($dialect, $link, $before, $outcome, shipments: 0);
    }

    #[DataProvider('dialects')]
    public function test_a_rebound_upcasting_serializer_reads_an_earlier_event_shape(string $dialect): void
    {
        $link = $this->connect($dialect);
        $link->execute(
            'INSERT INTO kinetis_events (aggregate_type, aggregate_root_id, version, payload) VALUES (?, ?, ?, ?)',
            ['kinetis.event_sourcing.tests.fixtures.order', 'o-up', 1, json_encode([
                'headers' => [
                    '__event_type' => 'kinetis.event_sourcing.tests.fixtures.order_placed',
                    '__aggregate_root_id' => 'o-up',
                    '__aggregate_root_id_type' => 'kinetis.event_sourcing.tests.fixtures.order_id',
                    '__aggregate_root_type' => 'kinetis.event_sourcing.tests.fixtures.order',
                    '__aggregate_root_version' => 1,
                    '__time_of_recording' => '2026-01-01 00:00:00.000000+0000',
                    '__time_of_recording_format' => 'Y-m-d H:i:s.uO',
                ],
                'payload' => ['order_id' => 'o-up', 'client' => 'acme'],
            ], JSON_THROW_ON_ERROR)],
        );
        $upcasting = static function (AppScope $app): void {
            $app->bind(MessageSerializer::class, static function (AppScope $app): MessageSerializer {
                /** @var ClassNameInflector $inflector */
                $inflector = $app->get(ClassNameInflector::class);

                return new UpcastingMessageSerializer(
                    new ConstructingMessageSerializer($inflector, new PayloadSerializerSupportingObjectMapperAndSerializablePayload()),
                    new ClientRenamedToCustomer(),
                );
            });
        };
        $orders = self::repositories($link, new RecordingOrderListener(), $upcasting)->for(Order::class);

        $order = $orders->retrieve(OrderId::fromString('o-up'));
        self::assertSame(['acme', 1], [$order->customer, $order->aggregateRootVersion()]);
        $order->ship();
        $orders->persist($order);

        $order = self::repositories($link, new RecordingOrderListener(), $upcasting)->for(Order::class)->retrieve(OrderId::fromString('o-up'));
        self::assertSame(['acme', true, 2], [$order->customer, $order->shipped, $order->aggregateRootVersion()]);
    }

    /** Loaded at version 1 while another writer appends version 2. */
    private static function staleOrder(AggregateRepositories $repositories): Order
    {
        $id = OrderId::fromString('o-9');
        $repositories->for(Order::class)->persist(Order::place($id, 'acme'));
        $stale = $repositories->for(Order::class)->retrieve($id);
        $current = $repositories->for(Order::class)->retrieve($id);
        $current->ship();
        $repositories->for(Order::class)->persist($current);

        return $stale;
    }

    /** Another aggregate's events and job first, then the stale append. */
    private static function appendSwallowingTheConflict(AggregateRepositories $repositories, SqlTransaction $tx, Order $stale): void
    {
        $repositories->for(Order::class, on: $tx)->persist(Order::place(OrderId::fromString('o-other'), 'acme'));
        $stale->ship();

        try {
            $repositories->for(Order::class, on: $tx)->persist($stale);
        } catch (AggregateVersionConflict) {
            // Swallowed: the mistake under test.
        }
    }

    /** @param array{int, int, int} $before */
    private function assertSwallowedConflictOutcome(string $dialect, SqlLink $link, array $before, ?\Throwable $outcome, int $shipments): void
    {
        if ($dialect === 'pgsql') {
            self::assertInstanceOf(TransactionAbortedException::class, $outcome);
            $first = $outcome->getPrevious();
            self::assertInstanceOf(QueryException::class, $first);
            self::assertTrue($first->isUniqueViolation(), 'the first failure is the refused append');
            self::assertSame($before, self::counts($link), 'nothing committed');

            return;
        }

        self::assertNull($outcome, 'MySQL commits the rest of the transaction');
        self::assertSame([$before[0] + 1, $before[1] + $shipments, $before[2] + 1], self::counts($link));
    }

    /** @param callable(): mixed $work */
    private static function outcome(callable $work): ?\Throwable
    {
        try {
            $work();

            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    /** @return array{int, int, int} events, shipments, jobs */
    private static function counts(SqlLink $link): array
    {
        return [self::rowCount($link, 'kinetis_events'), self::rowCount($link, 'acme_shipments'), self::rowCount($link, 'kinetis_queue_jobs')];
    }

    private static function orm(MysqliAsyncClient|PgsqlAsyncClient $link): OrmFactory
    {
        return OrmFactory::create($link, MetadataRegistry::fromClasses([Shipment::class]));
    }
}
