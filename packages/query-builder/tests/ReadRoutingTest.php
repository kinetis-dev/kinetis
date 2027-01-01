<?php

declare(strict_types=1);

namespace Kinetis\QueryBuilder\Tests;

use Closure;
use Kinetis\Persistence\Exception\ConnectionException;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\QueryBuilder\Query;
use Kinetis\QueryBuilder\Tests\Fixtures\FailingMysqlLink;
use Kinetis\QueryBuilder\Tests\Fixtures\PreparingSpyMysqlLink;
use Kinetis\QueryBuilder\Tests\Fixtures\RoutingSpyMysqlLink;
use Kinetis\QueryBuilder\Tests\Fixtures\SpyMysqlLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * On a link implementing RoutesReads, the select terminals run on its
 * reader() and every other terminal on the link itself; a connection
 * failure on the reader is the link's to rethrow or move.
 */
final class ReadRoutingTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(Query): mixed}>
     */
    public static function reads(): iterable
    {
        yield 'get' => [static fn (Query $q): mixed => $q->get()];
        yield 'first' => [static fn (Query $q): mixed => $q->first()];
        yield 'value' => [static fn (Query $q): mixed => $q->value('id')];
        yield 'pluck' => [static fn (Query $q): mixed => $q->pluck('id')];
        yield 'exists' => [static fn (Query $q): mixed => $q->exists()];
        yield 'count' => [static fn (Query $q): mixed => $q->count()];
        yield 'sum' => [static fn (Query $q): mixed => $q->sum('id')];
        yield 'min' => [static fn (Query $q): mixed => $q->min('id')];
        yield 'max' => [static fn (Query $q): mixed => $q->max('id')];
        yield 'avg' => [static fn (Query $q): mixed => $q->avg('id')];
        yield 'paginate' => [static fn (Query $q): mixed => $q->orderBy('id')->paginate(10)];
        yield 'cursorPaginate' => [static fn (Query $q): mixed => $q->cursorPaginate(10, null)];
    }

    /**
     * @return iterable<string, array{Closure(Query): mixed}>
     */
    public static function writes(): iterable
    {
        yield 'insert' => [static fn (Query $q): mixed => $q->insert(['id' => 1])];
        yield 'insertGetId' => [static fn (Query $q): mixed => $q->insertGetId(['name' => 'a'])];
        yield 'insertOrIgnore' => [static fn (Query $q): mixed => $q->insertOrIgnore(['id' => 1])];
        yield 'insertUsing' => [static fn (Query $q): mixed => $q->insertUsing(['id'], new Query(new SpyMysqlLink())->table('other')->select('id'))];
        yield 'upsert' => [static fn (Query $q): mixed => $q->upsert(['id' => 1, 'n' => 2], ['id'], ['n'])];
        yield 'update' => [static fn (Query $q): mixed => $q->where('id', '=', 1)->update(['n' => 2])];
        yield 'increment' => [static fn (Query $q): mixed => $q->where('id', '=', 1)->increment('n')];
        yield 'decrement' => [static fn (Query $q): mixed => $q->where('id', '=', 1)->decrement('n')];
        yield 'delete' => [static fn (Query $q): mixed => $q->where('id', '=', 1)->delete()];
    }

    /**
     * @param Closure(Query): mixed $terminal
     */
    #[DataProvider('reads')]
    public function test_a_select_terminal_runs_on_the_reader(Closure $terminal): void
    {
        $reader = new SpyMysqlLink();
        $link = new RoutingSpyMysqlLink([$reader]);

        $terminal(new Query($link)->table('items'));

        self::assertNotSame([], $reader->calls);
        self::assertSame([], $link->calls);
    }

    /**
     * @param Closure(Query): mixed $terminal
     */
    #[DataProvider('writes')]
    public function test_a_write_terminal_runs_on_the_link_itself(Closure $terminal): void
    {
        $reader = new SpyMysqlLink();
        $link = new RoutingSpyMysqlLink([$reader]);

        $terminal(new Query($link)->table('items'));

        self::assertSame([], $reader->calls);
        self::assertCount(1, $link->calls);
    }

    /**
     * The routing link implements no PrefersPreparedStatements; whether a
     * read binds or inlines is the answer of the link it runs on.
     */
    public function test_a_read_binds_or_inlines_as_its_reader_prefers(): void
    {
        $preparing = new PreparingSpyMysqlLink();
        new Query(new RoutingSpyMysqlLink([$preparing]))->table('items')->where('id', '=', 42)->get();

        $inlining = new SpyMysqlLink();
        new Query(new RoutingSpyMysqlLink([$inlining]))->table('items')->where('id', '=', 42)->get();

        self::assertSame(['execute', 'SELECT * FROM `items` WHERE `id` = ?', [42]], [$preparing->calls[0]->method, $preparing->calls[0]->sql, $preparing->calls[0]->params]);
        self::assertSame(['query', 'SELECT * FROM `items` WHERE `id` = 42'], [$inlining->calls[0]->method, $inlining->calls[0]->sql]);
    }

    public function test_a_read_the_link_moves_after_a_connection_failure_runs_once_more_on_the_new_reader(): void
    {
        $failure = new ConnectionException('replica gone');
        $replica = new FailingMysqlLink($failure);
        $primary = new SpyMysqlLink();
        $link = new RoutingSpyMysqlLink([$replica, $primary], moves: true);

        new Query($link)->table('items')->where('name', '=', 'a')->get();

        self::assertSame(1, $replica->attempts);
        self::assertSame([[$replica, $failure]], $link->failures);
        self::assertCount(1, $primary->calls);
        self::assertSame('SELECT * FROM `items` WHERE `name` = ?', $primary->calls[0]->sql);
    }

    public function test_a_connection_failure_the_link_rethrows_is_the_reads_outcome(): void
    {
        $failure = new ConnectionException('replica gone');
        $replica = new FailingMysqlLink($failure);
        $link = new RoutingSpyMysqlLink([$replica]);

        try {
            new Query($link)->table('items')->count();
            self::fail('The read succeeded.');
        } catch (ConnectionException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(1, $replica->attempts);
        self::assertCount(1, $link->failures);
    }

    /**
     * The server answered, so the failure is the statement's, and the
     * link never hears of it.
     */
    public function test_a_query_failure_on_the_reader_is_neither_reported_nor_retried(): void
    {
        $failure = new QueryException('syntax');
        $replica = new FailingMysqlLink($failure);
        $primary = new SpyMysqlLink();
        $link = new RoutingSpyMysqlLink([$replica, $primary], moves: true);

        try {
            new Query($link)->table('items')->exists();
            self::fail('The read succeeded.');
        } catch (QueryException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([], $link->failures);
        self::assertSame([], $primary->calls);
    }

    /**
     * A moved read that fails again is not moved a second time.
     */
    public function test_a_moved_read_is_retried_once_only(): void
    {
        $first = new FailingMysqlLink(new ConnectionException('first'));
        $secondFailure = new ConnectionException('second');
        $second = new FailingMysqlLink($secondFailure);
        $third = new SpyMysqlLink();
        $link = new RoutingSpyMysqlLink([$first, $second, $third], moves: true);

        try {
            new Query($link)->table('items')->first();
            self::fail('The read succeeded.');
        } catch (ConnectionException $e) {
            self::assertSame($secondFailure, $e);
        }

        self::assertSame([1, 1], [$first->attempts, $second->attempts]);
        self::assertCount(1, $link->failures);
        self::assertSame([], $third->calls);
    }
}
