<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests;

use Closure;
use DomainException;
use Fiber;
use Kinetis\Orm\EntityManager;
use Kinetis\Orm\Exception\ClosedEntityManagerException;
use Kinetis\Orm\Exception\CommitNotAcknowledgedException;
use Kinetis\Orm\Metadata\MetadataRegistry;
use Kinetis\Orm\OrmFactory;
use Kinetis\Orm\SessionTransaction;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlLink;
use Kinetis\Orm\Tests\Fixtures\SpyMysqlTransaction;
use Kinetis\Orm\Tests\Fixtures\Ticket;
use Kinetis\Persistence\Driver\BufferedSqlResult;
use Kinetis\Persistence\Exception\AfterCommitException;
use Kinetis\Persistence\Exception\TransactionException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;
use WeakReference;

/**
 * SessionTransaction::afterCommit(): the session runs its own list once
 * COMMIT returned, the flushed work was applied and the manager closed,
 * and drops it on every other ending.
 */
final class SessionAfterCommitTest extends TestCase
{
    private SpyMysqlLink $link;

    private SpyMysqlTransaction $transaction;

    private OrmFactory $factory;

    protected function setUp(): void
    {
        $this->link = new SpyMysqlLink();
        $this->link->transaction = $this->transaction = new SpyMysqlTransaction();
        $this->factory = OrmFactory::create($this->link, MetadataRegistry::fromClasses([Ticket::class]));
    }

    public function test_callbacks_run_in_order_after_commit_with_generated_identifiers_applied_and_the_manager_closed(): void
    {
        $this->transaction->queue(new BufferedSqlResult([], 1, null, 42));
        $ticket = new Ticket('Receipt');
        [$manager, $seen] = [null, []];

        $result = $this->factory->transaction(function (EntityManager $entities, SessionTransaction $tx) use ($ticket, &$manager, &$seen): string {
            $manager = $entities;
            $entities->persist($ticket);
            $entities->flush();
            // A flush that wrote seals the manager, not the session's transaction.
            $tx->afterCommit(function () use ($ticket, &$manager, &$seen): void {
                \assert($manager instanceof EntityManager);
                $seen[] = ['first', $ticket->id, $this->transaction->ends, $manager->isClosed()];
            });
            $tx->afterCommit(static function () use (&$seen): void {
                $seen[] = 'second';
            });

            self::assertSame([], $seen);

            return 'committed';
        });

        self::assertSame('committed', $result);
        self::assertSame([['first', 42, ['commit'], true], 'second'], $seen);
    }

    public function test_a_callback_may_open_a_session_of_its_own(): void
    {
        $inner = null;

        $this->factory->transaction(function (EntityManager $entities, SessionTransaction $tx) use (&$inner): void {
            $tx->afterCommit(function () use (&$inner): void {
                $this->link->transaction = new SpyMysqlTransaction();
                $inner = $this->factory->transaction(static fn (): string => 'second session');
            });
        });

        self::assertSame('second session', $inner);
        self::assertSame(2, $this->link->begins);
    }

    /**
     * @return iterable<string, array{Closure(SpyMysqlTransaction): void, Closure(EntityManager): void, class-string<Throwable>}>
     */
    public static function sessionsThatDoNotCommit(): iterable
    {
        $none = static function (): void {};

        yield 'the callback throws' => [$none, static fn (): never => throw new DomainException('declined'), DomainException::class];
        yield 'COMMIT is not acknowledged' => [
            static function (SpyMysqlTransaction $transaction): void {
                $transaction->onCommit = static fn (): never => throw new TransactionException('Commit refused.');
            },
            static function (): void {},
            CommitNotAcknowledgedException::class,
        ];
        yield 'the callback closes the manager' => [$none, static fn (EntityManager $entities): mixed => $entities->close(), ClosedEntityManagerException::class];
    }

    /**
     * @param Closure(SpyMysqlTransaction): void $script
     * @param Closure(EntityManager): void $then
     * @param class-string<Throwable> $expected
     */
    #[DataProvider('sessionsThatDoNotCommit')]
    public function test_a_session_that_does_not_commit_drops_its_callbacks_unrun(Closure $script, Closure $then, string $expected): void
    {
        $script($this->transaction);
        [$ran, $held, $kept, $thrown] = [false, null, null, null];

        try {
            // Only the registered callback holds $captured: the exception's
            // trace keeps this closure alive as an argument.
            $this->factory->transaction(static function (EntityManager $entities, SessionTransaction $tx) use ($then, &$ran, &$held, &$kept): void {
                $kept = $tx;
                $captured = new stdClass();
                $held = WeakReference::create($captured);
                $tx->afterCommit(static function () use ($captured, &$ran): void {
                    $ran = true;
                });
                unset($captured);
                $then($entities);
            });
        } catch (Throwable $e) {
            $thrown = $e;
        }

        self::assertInstanceOf($expected, $thrown);
        self::assertFalse($ran);
        self::assertInstanceOf(SessionTransaction::class, $kept);
        self::assertInstanceOf(WeakReference::class, $held);
        self::assertNull($held->get(), 'the kept session holds nothing its callbacks captured');
    }

    public function test_registration_from_another_fiber_is_refused(): void
    {
        $refusal = $this->factory->transaction(static function (EntityManager $entities, SessionTransaction $tx): ?Throwable {
            $fiber = new Fiber(static function () use ($tx): ?Throwable {
                try {
                    $tx->afterCommit(static fn (): null => null);
                } catch (Throwable $e) {
                    return $e;
                }

                return null;
            });
            $fiber->start();

            return $fiber->getReturn();
        });

        self::assertInstanceOf(TransactionException::class, $refusal);
        self::assertStringContainsString('only be registered from the Fiber that began the session', $refusal->getMessage());
    }

    public function test_registration_after_the_session_ended_is_refused(): void
    {
        $kept = $this->factory->transaction(static fn (EntityManager $entities, SessionTransaction $tx): SessionTransaction => $tx);

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('no longer open');

        $kept->afterCommit(static fn (): null => null);
    }

    public function test_every_callback_runs_and_the_first_failure_is_reported_after_the_commit(): void
    {
        $first = new DomainException('first');
        $ran = [];
        $manager = null;

        try {
            $this->factory->transaction(static function (EntityManager $entities, SessionTransaction $tx) use ($first, &$ran, &$manager): string {
                $manager = $entities;
                $tx->afterCommit(static function () use ($first, &$ran): never {
                    $ran[] = 1;

                    throw $first;
                });
                $tx->afterCommit(static function () use (&$ran): void {
                    $ran[] = 2;
                });
                $tx->afterCommit(static function () use (&$ran): never {
                    $ran[] = 3;

                    throw new LogicException('second');
                });

                return 'committed';
            });
            self::fail('Expected AfterCommitException.');
        } catch (AfterCommitException $e) {
            self::assertSame($first, $e->getPrevious());
            self::assertStringContainsString('The transaction committed, but 2 of its after-commit callbacks threw', $e->getMessage());
        }

        self::assertSame([1, 2, 3], $ran);
        self::assertSame(['commit'], $this->transaction->ends);
        self::assertInstanceOf(EntityManager::class, $manager);
        self::assertTrue($manager->isClosed());
    }
}
