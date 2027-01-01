<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge;

use InvalidArgumentException;
use Kinetis\Container\RequestScope;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Events\ListenerInvokerInterface;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Logging\SafeLogger;
use Kinetis\Persistence\Contract\SqlTransaction;
use Psr\EventDispatcher\StoppableEventInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Dispatches an event raised inside a SQL transaction so its listeners
 * act on the transaction's outcome, not before it. Autowired fresh per
 * request scope, like Kinetis\Events\EventDispatcher, from the same
 * EventListenerRegistry and ListenerInvokerInterface.
 *
 * Each listener takes one of three paths:
 *
 * - A queued listener is first offered to the TransactionalListenerInvoker,
 *   which writes its job on the transaction when the SQL queue shares the
 *   transaction's database: the job commits or rolls back with it.
 * - A queued listener it declines, or every queued listener when none is
 *   bound, runs through ListenerInvokerInterface once the transaction
 *   committed: a push to the configured queue, or an inline call without
 *   one.
 * - An in-process listener runs once the transaction committed.
 *
 * Nothing registered with the transaction runs on a rollback or an
 * unacknowledged COMMIT, and it dies with the transaction. An after-commit
 * listener that throws is reported to telemetry and logged at error level,
 * and the listeners after it still run, so no listener failure reaches the
 * committing caller. A failure while enlisting propagates from dispatch()
 * and leaves the transaction to its owner.
 *
 * The event's span settles when dispatch() returns, and covers each queued
 * listener's enlistment attempt. A listener running after the commit is
 * reported then, outside that span. A stoppable event is refused, because
 * deferred listeners cannot see a propagation stop decided at dispatch
 * time.
 */
final readonly class TransactionalEventDispatcher
{
    public function __construct(
        private RequestScope $scope,
        private EventListenerRegistry $listeners,
        private ListenerInvokerInterface $listenerInvoker,
        private ?TransactionalListenerInvoker $transactionalInvoker,
    ) {}

    /**
     * @throws InvalidArgumentException for a StoppableEventInterface event
     */
    public function dispatch(SqlTransaction $transaction, object $event): void
    {
        if ($event instanceof StoppableEventInterface) {
            throw new InvalidArgumentException(
                $event::class . ' is a StoppableEventInterface event, and a transactional dispatch runs its '
                . 'listeners after the commit, where no listener can stop the ones after it. Dispatch it '
                . 'through Kinetis\\Events\\EventDispatcher.',
            );
        }

        $telemetry = Telemetry::global();
        $eventToken = $telemetry->eventDispatched($event::class);

        try {
            foreach ($this->listeners->listenersFor($event::class) as $listener) {
                if ($listener['queued'] && $this->enlist($transaction, $listener['class'], $listener['method'], $event)) {
                    continue;
                }

                $transaction->afterCommit(function () use ($listener, $event): void {
                    $this->afterCommit($listener['class'], $listener['method'], $listener['queued'], $event);
                });
            }
        } finally {
            $telemetry->eventSettled($eventToken);
        }
    }

    /** @param class-string $class */
    private function enlist(SqlTransaction $transaction, string $class, string $method, object $event): bool
    {
        if ($this->transactionalInvoker === null) {
            return false;
        }

        $telemetry = Telemetry::global();
        $token = $telemetry->listenerInvoked($class, $method);

        try {
            $enlisted = $this->transactionalInvoker->enlist($transaction, $class, $method, $event);
        } catch (Throwable $e) {
            $telemetry->listenerReturned($token, $e);

            throw $e;
        }

        $telemetry->listenerReturned($token, null);

        return $enlisted;
    }

    /** @param class-string $class */
    private function afterCommit(string $class, string $method, bool $queued, object $event): void
    {
        $telemetry = Telemetry::global();
        $token = $telemetry->listenerInvoked($class, $method);

        try {
            if ($queued) {
                $this->listenerInvoker->invoke($class, $method, $event, $this->scope);
            } else {
                /** @var object $listener */
                $listener = $this->scope->get($class);
                // The listener registry found the method on its class at discovery.
                $listener->{$method}($event); // @phpstan-ignore method.dynamicName
            }

            $telemetry->listenerReturned($token, null);
        } catch (Throwable $e) {
            $telemetry->listenerReturned($token, $e);

            // The request scope may be disposed by the time the transaction
            // commits; the application's logger still takes the report.
            SafeLogger::logFrom(
                function (): LoggerInterface {
                    /** @var LoggerInterface */
                    return ($this->scope->isDisposed() ? $this->scope->appScope() : $this->scope)
                        ->get(LoggerInterface::class);
                },
                LogLevel::ERROR,
                "An after-commit listener {$class}::{$method}() failed for " . $event::class . '; the transaction stays committed.',
                ['exception' => $e],
            );
        }
    }
}
