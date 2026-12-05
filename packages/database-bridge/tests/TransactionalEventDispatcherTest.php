<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use InvalidArgumentException;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\DatabaseBridge\TransactionalEventDispatcher;
use Kinetis\DatabaseBridge\TransactionalListenerInvoker;
use Kinetis\DatabaseBridge\Tests\Fixtures\CommittingSqlTransaction;
use Kinetis\DatabaseBridge\Tests\Fixtures\EventTelemetry;
use Kinetis\DatabaseBridge\Tests\Fixtures\InMemoryLogger;
use Kinetis\DatabaseBridge\Tests\Fixtures\ParcelListeners;
use Kinetis\DatabaseBridge\Tests\Fixtures\ParcelLog;
use Kinetis\DatabaseBridge\Tests\Fixtures\ParcelShipped;
use Kinetis\DatabaseBridge\Tests\Fixtures\QueuedParcelListener;
use Kinetis\DatabaseBridge\Tests\Fixtures\RecordingListenerInvoker;
use Kinetis\DatabaseBridge\Tests\Fixtures\ScriptedTransactionalInvoker;
use Kinetis\DatabaseBridge\Tests\Fixtures\StoppableParcelShipped;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Events\ListenerInvokerInterface;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * TransactionalEventDispatcher ties each listener to the transaction's
 * outcome: in-process listeners and declined queued listeners run after
 * the commit, an enlisted queued listener is written on the transaction,
 * and nothing runs on a rollback.
 */
final class TransactionalEventDispatcherTest extends TestCase
{
    private ParcelLog $log;

    private InMemoryLogger $logger;

    private EventTelemetry $telemetry;

    protected function setUp(): void
    {
        $this->log = new ParcelLog();
        $this->logger = new InMemoryLogger();
        $this->telemetry = new EventTelemetry();
        Telemetry::global()->swap($this->telemetry);
    }

    protected function tearDown(): void
    {
        Telemetry::global()->swap(new NullTelemetry());
    }

    public function test_in_process_listeners_run_only_after_the_commit(): void
    {
        $scope = $this->scope([ParcelListeners::class]);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));

        self::assertSame([], $this->log->entries, 'nothing runs before COMMIT');
        self::assertSame(2, $transaction->pending());

        $transaction->commit();

        self::assertSame(['failing:7', 'recording:7'], $this->log->entries);
    }

    public function test_a_rollback_runs_nothing(): void
    {
        $scope = $this->scope([ParcelListeners::class, QueuedParcelListener::class]);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));
        $transaction->rollback();

        self::assertSame([], $this->log->entries);
    }

    public function test_a_throwing_listener_is_reported_and_logged_and_the_rest_still_run(): void
    {
        $scope = $this->scope([ParcelListeners::class]);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));
        $transaction->commit();

        self::assertSame(['failing:7', 'recording:7'], $this->log->entries, 'no AfterCommitException: the failure stayed inside');
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertStringContainsString(ParcelListeners::class . '::failing()', $this->logger->records[0]['message']);
        self::assertInstanceOf(RuntimeException::class, $this->logger->records[0]['context']['exception']);

        $failures = array_values(array_filter($this->telemetry->moments, static fn (array $m): bool => $m[0] === 'listenerReturned' && $m[2] !== null));
        self::assertCount(1, $failures);
        self::assertSame($this->logger->records[0]['context']['exception'], $failures[0][2]);
    }

    public function test_the_event_span_settles_at_dispatch_and_after_commit_listeners_are_reported_when_they_run(): void
    {
        $scope = $this->scope([ParcelListeners::class]);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));

        self::assertSame([['eventDispatched', 1, ParcelShipped::class], ['eventSettled', 1, null]], $this->telemetry->moments);

        $transaction->commit();

        self::assertSame(
            ['eventDispatched', 'eventSettled', 'listenerInvoked', 'listenerReturned', 'listenerInvoked', 'listenerReturned'],
            array_column($this->telemetry->moments, 0),
        );
    }

    public function test_an_enlisted_queued_listener_is_written_at_dispatch_and_never_pushed_after_the_commit(): void
    {
        $invoker = new ScriptedTransactionalInvoker($this->log, enlists: true);
        $scope = $this->scope([QueuedParcelListener::class], $invoker);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));

        self::assertSame(['enlist:' . QueuedParcelListener::class . '::notify'], $this->log->entries);
        self::assertSame(0, $transaction->pending());
        self::assertSame(
            ['eventDispatched', 'listenerInvoked', 'listenerReturned', 'eventSettled'],
            array_column($this->telemetry->moments, 0),
            'the enlistment is the listener\'s work inside the event span',
        );

        $transaction->commit();

        self::assertSame(['enlist:' . QueuedParcelListener::class . '::notify'], $this->log->entries);
    }

    public function test_a_declined_queued_listener_is_pushed_through_the_listener_invoker_after_the_commit(): void
    {
        $invoker = new ScriptedTransactionalInvoker($this->log, enlists: false);
        $scope = $this->scope([QueuedParcelListener::class], $invoker);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));

        self::assertSame(['enlist:' . QueuedParcelListener::class . '::notify'], $this->log->entries);

        $transaction->commit();

        self::assertSame(
            ['enlist:' . QueuedParcelListener::class . '::notify', 'pushed:' . QueuedParcelListener::class . '::notify'],
            $this->log->entries,
        );
    }

    public function test_without_a_transactional_invoker_a_queued_listener_takes_the_after_commit_path(): void
    {
        $scope = $this->scope([QueuedParcelListener::class]);
        $transaction = new CommittingSqlTransaction();

        $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));
        self::assertSame([], $this->log->entries);

        $transaction->commit();

        self::assertSame(['pushed:' . QueuedParcelListener::class . '::notify'], $this->log->entries);
    }

    public function test_a_failing_enlistment_propagates_and_registers_nothing(): void
    {
        $invoker = new ScriptedTransactionalInvoker($this->log, enlists: true);
        $failure = new RuntimeException('INSERT denied.');
        $invoker->failure = $failure;
        $scope = $this->scope([QueuedParcelListener::class], $invoker);
        $transaction = new CommittingSqlTransaction();

        try {
            $scope->get(TransactionalEventDispatcher::class)->dispatch($transaction, new ParcelShipped(7));
            self::fail('Expected the enlistment failure.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(0, $transaction->pending());
        self::assertSame('eventSettled', array_column($this->telemetry->moments, 0)[3]);
        self::assertSame($failure, $this->telemetry->moments[2][2]);
    }

    public function test_a_stoppable_event_is_refused(): void
    {
        $scope = $this->scope([ParcelListeners::class]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StoppableEventInterface');

        $scope->get(TransactionalEventDispatcher::class)->dispatch(new CommittingSqlTransaction(), new StoppableParcelShipped());
    }

    /** @param list<class-string> $listeners */
    private function scope(array $listeners, ?TransactionalListenerInvoker $invoker = null): RequestScope
    {
        $registry = new EventListenerRegistry();

        foreach ($listeners as $listener) {
            $registry->register($listener);
        }

        $app = new AppScope();
        $app->instance(EventListenerRegistry::class, $registry);
        $app->instance(ParcelLog::class, $this->log);
        $app->instance(LoggerInterface::class, $this->logger);
        $app->instance(ListenerInvokerInterface::class, new RecordingListenerInvoker($this->log));

        if ($invoker !== null) {
            $app->instance(TransactionalListenerInvoker::class, $invoker);
        }

        $app->boot();

        return $app->createRequestScope();
    }
}
