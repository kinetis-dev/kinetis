<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\UnableToPersistMessages;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\EventSourcing\AggregateRepositories;
use Kinetis\EventSourcing\AggregateVersionConflict;
use Kinetis\EventSourcing\PackageBootstrap;
use Kinetis\EventSourcing\Tests\Fixtures\Order;
use Kinetis\EventSourcing\Tests\Fixtures\OrderId;
use Kinetis\EventSourcing\Tests\Fixtures\OrderPlaced;
use Kinetis\EventSourcing\Tests\Fixtures\OrderShipped;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingOrderListener;
use Kinetis\EventSourcing\Tests\Fixtures\RecordingSqlTransaction;
use Kinetis\EventSourcing\Tests\Fixtures\TransactionOnlyLink;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Events\ListenerInvokerInterface;
use Kinetis\Events\SynchronousListenerInvoker;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\TransactionGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class EventSourcedRepositoryTest extends TestCase
{
    public function test_versions_and_stream_headers_match_eventsauce_for_an_aggregate_loaded_at_n_with_k_new_events(): void
    {
        $id = OrderId::fromString('o-1');
        $ours = self::loadedAtThree($id);
        $theirs = self::loadedAtThree($id);
        $transaction = new RecordingSqlTransaction();
        [$scope, $repositories] = self::repositories(new TransactionOnlyLink($transaction));

        $repositories->for(Order::class, on: $transaction)->persist($ours);
        $upstream = new InMemoryMessageRepository();
        new EventSourcedAggregateRootRepository(Order::class, $upstream, decorator: $scope->get(MessageDecorator::class), classNameInflector: $scope->get(ClassNameInflector::class))->persist($theirs);

        self::assertCount(1, $transaction->executed, 'every message goes out in one statement');
        $params = $transaction->executed[0][1];
        $expected = array_map(static fn ($message): array => [
            $message->aggregateRootType(),
            $message->aggregateRootId()?->toString(),
            $message->aggregateVersion(),
        ], iterator_to_array($upstream->retrieveAll($id), false));

        self::assertSame($expected, [array_slice($params, 0, 3), array_slice($params, 4, 3)]);
        self::assertSame([4, 5], array_column($expected, 2));
    }

    public function test_a_callers_transaction_is_written_on_and_never_ended(): void
    {
        $transaction = new RecordingSqlTransaction();
        [, $repositories] = self::repositories(new TransactionOnlyLink($transaction));

        $repositories->for(Order::class, on: $transaction)->persist(Order::place(OrderId::fromString('o-1'), 'acme'));

        self::assertCount(1, $transaction->executed);
        self::assertCount(1, $transaction->afterCommit, 'the in-process listener waits for the commit');
        self::assertSame([0, 0, 0], [$transaction->commits, $transaction->rollbacks, $transaction->closes]);
    }

    public function test_on_the_pool_it_commits_a_transaction_of_its_own(): void
    {
        $transaction = new RecordingSqlTransaction();
        [, $repositories] = self::repositories(new TransactionOnlyLink($transaction));

        $repositories->for(Order::class)->persist(Order::place(OrderId::fromString('o-1'), 'acme'));

        self::assertCount(1, $transaction->executed);
        self::assertSame([1, 0], [$transaction->commits, $transaction->rollbacks]);
    }

    public function test_an_aggregate_with_nothing_recorded_writes_nothing(): void
    {
        $transaction = new RecordingSqlTransaction();
        [, $repositories] = self::repositories(new TransactionOnlyLink($transaction));
        $order = Order::place(OrderId::fromString('o-1'), 'acme');
        $order->releaseEvents();

        $repositories->for(Order::class)->persist($order);

        self::assertSame([[], 0], [$transaction->executed, $transaction->commits]);
    }

    public function test_a_unique_violation_is_a_version_conflict_and_rolls_the_own_transaction_back(): void
    {
        $transaction = new RecordingSqlTransaction();
        $refusal = new QueryException('Duplicate entry', 'INSERT', vendorCode: 1062, sqlState: '23000');
        $transaction->failExecuteWith = $refusal;
        [, $repositories] = self::repositories(new TransactionOnlyLink($transaction));

        try {
            $repositories->for(Order::class)->persist(Order::place(OrderId::fromString('o-1'), 'acme'));
            self::fail('The append was not refused.');
        } catch (AggregateVersionConflict $conflict) {
            self::assertSame($refusal, $conflict->getPrevious());
        }

        self::assertSame([0, 1], [$transaction->commits, $transaction->rollbacks]);
        self::assertSame([], $transaction->afterCommit, 'nothing was dispatched');
    }

    public function test_any_other_statement_failure_is_unable_to_persist_messages(): void
    {
        $transaction = new RecordingSqlTransaction();
        $deadlock = new QueryException('Deadlock found', 'INSERT', vendorCode: 1213, sqlState: '40001');
        $transaction->failExecuteWith = $deadlock;
        [, $repositories] = self::repositories(new TransactionOnlyLink($transaction));

        try {
            $repositories->for(Order::class, on: $transaction)->persist(Order::place(OrderId::fromString('o-1'), 'acme'));
            self::fail('The append did not fail.');
        } catch (UnableToPersistMessages $failure) {
            self::assertSame($deadlock, $failure->getPrevious());
        }
    }

    private static function loadedAtThree(OrderId $id): Order
    {
        $history = (static function () use ($id) {
            yield new OrderPlaced($id->toString(), 'acme');
            yield new OrderShipped($id->toString());
            yield new OrderShipped($id->toString());

            return 3;
        })();
        $order = Order::reconstituteFromEvents($id, $history);
        $order->ship();
        $order->ship();

        return $order;
    }

    /** @return array{RequestScope, AggregateRepositories} */
    private static function repositories(SqlLink $link): array
    {
        $registry = new EventListenerRegistry();
        $registry->register(RecordingOrderListener::class);

        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->instance(SqlLink::class, $link);
        $app->instance(LoggerInterface::class, new NullLogger());
        $app->instance(EventListenerRegistry::class, $registry);
        $app->instance(ListenerInvokerInterface::class, new SynchronousListenerInvoker());
        $app->onRequestScopeCreated(static function (RequestScope $scope): void {
            $scope->bind(TransactionGuard::class, static fn (): TransactionGuard => new TransactionGuard(new NullLogger()));
        });
        $app->boot();
        $scope = $app->createRequestScope();

        return [$scope, $scope->get(AggregateRepositories::class)];
    }
}
