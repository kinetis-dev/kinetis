<?php

declare(strict_types=1);

namespace Kinetis\DatabaseBridge\Tests;

use Closure;
use Kinetis\DatabaseBridge\MysqlReadReplicaLink;
use Kinetis\DatabaseBridge\ReadReplicas;
use Kinetis\DatabaseBridge\Tests\Fixtures\InMemoryLogger;
use Kinetis\DatabaseBridge\Tests\Fixtures\ServerMysqlLink;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Driver\StaleConnectionException;
use Kinetis\Persistence\Exception\ConnectionException;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\QueryBuilder\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The routing decision of one request's read-replica link, over stub
 * servers: which server a read and a statement reach, when the request
 * pins itself to the primary, and what a down replica costs a request.
 */
final class ReadReplicaLinkTest extends TestCase
{
    private ServerMysqlLink $primary;

    /** @var array<string, ServerMysqlLink> */
    private array $servers = [];

    /** @var array<string, int> connect attempts per host */
    private array $connects = [];

    /** @var array<string, ConnectionException> hosts that refuse to connect */
    private array $refusing = [];

    private float $now = 1000.0;

    /** Whether a connect suspends its Fiber, as the native Postgres driver's does, and builds a new pool */
    private bool $suspendingConnects = false;

    /** @var list<ServerMysqlLink> every pool a suspending connect built */
    private array $built = [];

    private InMemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->primary = new ServerMysqlLink('primary');
        $this->logger = new InMemoryLogger();
    }

    /**
     * @param list<string> $hosts
     */
    private function replicas(array $hosts = ['replica'], bool $fallsBack = true): ReadReplicas
    {
        $replicas = new ReadReplicas(
            'default',
            $hosts,
            function (string $host): ServerMysqlLink {
                $this->connects[$host] = ($this->connects[$host] ?? 0) + 1;

                if (isset($this->refusing[$host])) {
                    throw $this->refusing[$host];
                }

                if ($this->suspendingConnects) {
                    \Fiber::suspend();

                    return $this->built[] = $this->servers[$host] = new ServerMysqlLink($host);
                }

                return $this->servers[$host] ??= new ServerMysqlLink($host);
            },
            $fallsBack,
            fn (): float => $this->now,
        );
        $replicas->open($this->primary, $this->logger);

        return $replicas;
    }

    private static function read(MysqlReadReplicaLink $link): string
    {
        /** @var array{server: string} $row */
        $row = new Query($link)->table('markers')->first() ?? ['server' => 'none'];

        return $row['server'];
    }

    public function test_a_read_reaches_the_replica_the_request_picked_and_a_statement_the_primary(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());

        self::assertSame('replica', self::read($link));
        self::assertSame($link->reader(), $link->reader());
        self::assertSame([], $this->primary->statements);
    }

    /**
     * @return iterable<string, array{Closure(MysqlReadReplicaLink): mixed}>
     */
    public static function pinningCalls(): iterable
    {
        yield 'query()' => [static fn (MysqlReadReplicaLink $link): mixed => $link->query('SELECT 1')];
        yield 'execute()' => [static fn (MysqlReadReplicaLink $link): mixed => $link->execute('UPDATE t SET n = ?', [1])];
        yield 'executeAll()' => [static fn (MysqlReadReplicaLink $link): mixed => $link->executeAll([['DELETE FROM t', []]])];
        yield 'beginTransaction()' => [static fn (MysqlReadReplicaLink $link): mixed => $link->beginTransaction()];
        yield 'a query-builder write' => [static fn (MysqlReadReplicaLink $link): mixed => new Query($link)->table('t')->insert(['n' => 1])];
    }

    /**
     * The link cannot tell a raw read from a write, so every statement
     * sent to it runs on the primary and pins the request there, before
     * and after its replica was picked alike.
     *
     * @param Closure(MysqlReadReplicaLink): mixed $call
     */
    #[DataProvider('pinningCalls')]
    public function test_a_statement_on_the_link_runs_on_the_primary_and_pins_later_reads_there(Closure $call): void
    {
        $replicas = $this->replicas();
        $before = new MysqlReadReplicaLink($this->primary, $replicas);
        $after = new MysqlReadReplicaLink($this->primary, $replicas);
        self::assertSame('replica', self::read($after));

        $call($before);
        $call($after);

        self::assertSame(['primary', 'primary'], [self::read($before), self::read($after)]);
        self::assertSame($this->primary, $before->reader());
        self::assertNotSame([], $this->primary->statements);
    }

    public function test_a_transaction_begins_on_the_primary(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());

        $transaction = $link->beginTransaction();
        $transaction->execute('UPDATE t SET n = 1');

        self::assertSame(1, $this->primary->begins);
        self::assertSame(['UPDATE t SET n = 1'], $this->primary->statements);
        self::assertSame([], $this->servers['replica']->statements);
    }

    /**
     * Pinning is the request's, not the link object's alone: a new
     * request starts unpinned and reads its replica.
     */
    public function test_the_next_request_reads_its_replica_whatever_an_earlier_one_wrote(): void
    {
        $replicas = $this->replicas();
        $writer = new MysqlReadReplicaLink($this->primary, $replicas);
        $writer->execute('UPDATE t SET n = 1');

        self::assertSame('replica', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame('primary', self::read($writer));
    }

    public function test_each_request_picks_one_replica_uniformly(): void
    {
        $replicas = $this->replicas(['a', 'b', 'c']);
        $seen = [];

        for ($i = 0; $i < 300; $i++) {
            $link = new MysqlReadReplicaLink($this->primary, $replicas);
            $first = self::read($link);
            self::assertSame($first, self::read($link), 'a request keeps its replica');
            $seen[$first] = ($seen[$first] ?? 0) + 1;
        }

        ksort($seen);
        self::assertSame(['a', 'b', 'c'], array_keys($seen));

        foreach ($seen as $count) {
            self::assertGreaterThan(50, $count);
        }
    }

    public function test_identity_and_json_depth_are_the_primarys(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());

        self::assertSame('mysql://primary:3306/app', $link->databaseIdentity());
        self::assertSame(100, $link->jsonDepth());
    }

    /**
     * A stale pooled connection is a connection failure like any other:
     * the replica is down, the read runs once on the primary, and the
     * request stays there.
     */
    public function test_a_connection_failure_on_the_replica_moves_the_read_to_the_primary_and_pins_the_request(): void
    {
        $replicas = $this->replicas();
        $link = new MysqlReadReplicaLink($this->primary, $replicas);
        self::assertSame('replica', self::read($link));
        $this->servers['replica']->failure = new StaleConnectionException('gone away');

        self::assertSame('primary', self::read($link));
        self::assertSame('primary', self::read($link));
        self::assertCount(2, $this->servers['replica']->statements, 'the failed read was not sent there again');
        self::assertSame('warning', $this->logger->records[0]['level'] ?? null);
        self::assertSame('replica', $this->logger->records[0]['context']['host'] ?? null);
    }

    public function test_a_replica_that_failed_is_skipped_by_later_requests_until_its_cooldown_ends(): void
    {
        $replicas = $this->replicas(['a', 'b']);
        $this->servers['a']->failure = new ConnectionException('refused');

        // Whichever request picks "a" marks it down.
        for ($i = 0; $i < 100 && $this->servers['a']->statements === []; $i++) {
            self::read(new MysqlReadReplicaLink($this->primary, $replicas));
        }

        self::assertCount(1, $this->servers['a']->statements);

        for ($i = 0; $i < 50; $i++) {
            self::assertSame('b', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        }

        self::assertCount(1, $this->servers['a']->statements, 'no request reached the down replica');

        $this->now += 31.0;
        $this->servers['a']->failure = null;
        $seen = [];

        for ($i = 0; $i < 100; $i++) {
            $seen[self::read(new MysqlReadReplicaLink($this->primary, $replicas))] = true;
        }

        self::assertArrayHasKey('a', $seen, 'the replica is read again after its cooldown');
    }

    /**
     * A replica that could not connect at boot is down from the start:
     * while its cooldown holds, a request makes no connect attempt and
     * reads the primary; the first request after it connects again.
     */
    public function test_a_replica_that_cannot_connect_costs_one_attempt_per_cooldown(): void
    {
        $this->refusing['replica'] = new ConnectionException('timed out');
        $replicas = $this->replicas();

        self::assertSame(['replica' => 1], $this->connects);
        self::assertSame('primary', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame('primary', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame(['replica' => 1], $this->connects, 'no connect attempt inside the cooldown');

        $this->now += 31.0;
        self::assertSame('primary', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame(['replica' => 2], $this->connects, 'one attempt once the cooldown ended');

        $this->now += 31.0;
        unset($this->refusing['replica']);
        self::assertSame('replica', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame(['replica' => 3], $this->connects);
    }

    /**
     * Once the cooldown ends, requests arriving while the first one's
     * connect is suspended neither connect nor wait: they read the
     * primary, and the one pool built is the one close() closes.
     */
    public function test_one_connect_per_replica_is_in_flight_and_reads_meanwhile_move_to_the_primary(): void
    {
        $this->refusing['replica'] = new ConnectionException('timed out');
        $replicas = $this->replicas();
        $this->now += 31.0;
        unset($this->refusing['replica']);
        $this->suspendingConnects = true;

        $requests = [];

        for ($i = 0; $i < 3; $i++) {
            $requests[$i] = new \Fiber(fn (): string => self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
            $requests[$i]->start();
        }

        self::assertTrue($requests[0]->isSuspended(), 'the first request connects the replica');
        self::assertSame(['primary', 'primary'], [$requests[1]->getReturn(), $requests[2]->getReturn()]);

        try {
            $replicas->readinessChecks('db.default')[0]->check();
            self::fail('A connecting replica passed its check.');
        } catch (ConnectionException $e) {
            self::assertSame('The read replica replica is connecting.', $e->getMessage());
        }

        $requests[0]->resume();
        self::assertSame('replica', $requests[0]->getReturn());
        self::assertSame('replica', self::read(new MysqlReadReplicaLink($this->primary, $replicas)));
        self::assertSame(['replica' => 2], $this->connects, 'one attempt at boot and one after the cooldown');

        $replicas->close();
        self::assertSame([1], array_map(static fn (ServerMysqlLink $pool): int => $pool->closeCalls, $this->built));
    }

    /**
     * Two Fibers of one request read while the first one's pick connects
     * a replica: the request keeps the replica picked first, the one a
     * connection failure is then reported against.
     */
    public function test_a_request_keeps_the_replica_picked_first_while_another_fiber_connected_one(): void
    {
        $this->refusing['a'] = new ConnectionException('timed out');
        $replicas = $this->replicas(['a', 'b']);
        $this->now += 31.0;
        unset($this->refusing['a']);
        $this->suspendingConnects = true;

        for ($i = 0; $i < 100; $i++) {
            $link = new MysqlReadReplicaLink($this->primary, $replicas);
            $connecting = new \Fiber(static fn (): MysqlLink|PostgresLink => $link->reader());
            $connecting->start();

            if (!$connecting->isSuspended()) {
                continue;
            }

            $picked = $link->reader();
            self::assertSame($this->servers['b'], $picked, 'the connecting replica is not picked');

            $connecting->resume();
            self::assertSame($picked, $connecting->getReturn());
            self::assertSame($picked, $link->reader());

            return;
        }

        self::fail('No request picked the replica that was down.');
    }

    public function test_a_request_that_wrote_while_its_replica_connected_reads_the_primary(): void
    {
        $this->refusing['replica'] = new ConnectionException('timed out');
        $replicas = $this->replicas();
        $this->now += 31.0;
        unset($this->refusing['replica']);
        $this->suspendingConnects = true;

        $link = new MysqlReadReplicaLink($this->primary, $replicas);
        $reading = new \Fiber(static fn (): string => self::read($link));
        $reading->start();
        $link->execute('UPDATE t SET n = 1');
        $reading->resume();

        self::assertSame('primary', $reading->getReturn());
    }

    /**
     * The server answered, so the replica is fine and the statement is
     * wrong: the failure is the read's, and nothing is marked or moved.
     */
    public function test_a_query_failure_on_the_replica_propagates_without_a_retry(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());
        self::read($link);
        $this->servers['replica']->failure = $failure = new QueryException('no such table');

        try {
            self::read($link);
            self::fail('The read succeeded.');
        } catch (QueryException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([], $this->primary->statements);
        self::assertSame($this->servers['replica'], $link->reader());
        self::assertSame([], $this->logger->records);
    }

    public function test_with_the_fail_fallback_a_connection_failure_on_the_replica_propagates(): void
    {
        $replicas = $this->replicas(fallsBack: false);
        $link = new MysqlReadReplicaLink($this->primary, $replicas);
        self::read($link);
        $this->servers['replica']->failure = $failure = new ConnectionException('gone away');

        try {
            self::read($link);
            self::fail('The read succeeded.');
        } catch (ConnectionException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([], $this->primary->statements, 'the request did not fall back');
        self::assertCount(1, $this->logger->records, 'the replica is down');

        try {
            self::read(new MysqlReadReplicaLink($this->primary, $replicas));
            self::fail('A request read while every replica is down.');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('Every read replica of the "default" database connection is down', $e->getMessage());
        }

        self::assertCount(2, $this->servers['replica']->statements, 'the down replica was not reached');
        self::assertSame([], $this->primary->statements);
    }

    /**
     * The failed read stands, and the request's next read picks again,
     * which skips the down replica.
     */
    public function test_with_the_fail_fallback_a_request_whose_replica_failed_reads_another(): void
    {
        $replicas = $this->replicas(['a', 'b'], fallsBack: false);

        for ($i = 0; $i < 100; $i++) {
            $link = new MysqlReadReplicaLink($this->primary, $replicas);

            if (self::read($link) === 'a') {
                break;
            }
        }

        self::assertSame($this->servers['a'], $link->reader());
        $this->servers['a']->failure = new ConnectionException('gone away');

        try {
            self::read($link);
            self::fail('The read succeeded.');
        } catch (ConnectionException) {
        }

        $reached = count($this->servers['a']->statements);
        self::assertSame('b', self::read($link));
        self::assertCount($reached, $this->servers['a']->statements, 'the down replica was not reached');
        self::assertSame([], $this->primary->statements);
    }

    public function test_with_the_fail_fallback_a_replica_that_cannot_connect_fails_the_boot(): void
    {
        $this->refusing['replica'] = $failure = new ConnectionException('timed out');

        try {
            $this->replicas(fallsBack: false);
            self::fail('The replicas opened.');
        } catch (ConnectionException $e) {
            self::assertSame($failure, $e);
        }
    }

    /**
     * Two concurrently() tasks of one request hold the replica when it
     * dies: each read moves to the primary once, and the replica is
     * marked down, and logged, once.
     */
    public function test_concurrent_reads_that_fail_on_the_replica_each_move_to_the_primary(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());
        $first = $link->reader();
        $second = $link->reader();
        self::assertSame($this->servers['replica'], $first);
        self::assertSame($first, $second);

        $link->readerFailed($first, new StaleConnectionException('A: gone'));
        self::assertSame($this->primary, $link->reader());

        $link->readerFailed($second, new StaleConnectionException('B: gone'));
        self::assertSame($this->primary, $link->reader());
        self::assertCount(1, $this->logger->records, 'the replica was marked down once');
        self::assertSame('A: gone', $this->logger->records[0]['context']['message'] ?? null);
    }

    /**
     * A write in one task pins the request while another task's replica
     * read is in flight; that read's connection failure still moves it to
     * the primary.
     */
    public function test_a_replica_read_that_fails_after_a_write_pinned_the_request_moves_to_the_primary(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());
        $held = $link->reader();
        self::assertSame($this->servers['replica'], $held);

        $link->execute('UPDATE t SET n = 1');
        $link->readerFailed($held, new ConnectionException('gone away'));

        self::assertSame($this->primary, $link->reader());
        self::assertCount(1, $this->logger->records, 'the replica is down');
    }

    public function test_a_failure_on_a_reader_that_is_not_the_requests_replica_stands(): void
    {
        $link = new MysqlReadReplicaLink($this->primary, $this->replicas());
        $link->execute('UPDATE t SET n = 1');
        $failure = new ConnectionException('primary gone');

        $this->expectExceptionObject($failure);

        $link->readerFailed($this->primary, $failure);
    }

    public function test_close_closes_the_primary_and_the_replicas_close_their_pools(): void
    {
        $replicas = $this->replicas(['a', 'b']);
        $link = new MysqlReadReplicaLink($this->primary, $replicas);

        $link->close();
        $replicas->close();

        self::assertTrue($link->isClosed());
        self::assertSame([1, 1, 1], [$this->primary->closeCalls, $this->servers['a']->closeCalls, $this->servers['b']->closeCalls]);
    }

    /**
     * A fail-mode readiness check: `SELECT 1` on its replica, a connection
     * failure marking it down, and no attempt at all while it is down.
     */
    public function test_a_replica_check_selects_1_and_fails_a_down_replica_without_reaching_it(): void
    {
        $replicas = $this->replicas(fallsBack: false);
        [$check] = $replicas->readinessChecks('db.default');

        $check->check();
        self::assertSame('db.default replica replica', $check->name());
        self::assertSame(['SELECT 1'], $this->servers['replica']->statements);

        $this->servers['replica']->failure = new ConnectionException('gone away');

        foreach (['gone away', 'The read replica replica is down.'] as $message) {
            try {
                $check->check();
                self::fail('A failing replica passed its check.');
            } catch (ConnectionException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }

        self::assertCount(2, $this->servers['replica']->statements, 'the down replica was not reached');
    }

    public function test_a_replica_check_before_the_replicas_open_checks_nothing(): void
    {
        $replicas = new ReadReplicas('default', ['replica'], static fn (string $host): ServerMysqlLink => throw new \LogicException('connected'), false);

        $replicas->readinessChecks('db.default')[0]->check();

        $this->addToAssertionCount(1);
    }
}
