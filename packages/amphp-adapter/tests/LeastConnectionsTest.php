<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\AmphpAdapter\LeastConnections;
use PHPUnit\Framework\TestCase;

final class LeastConnectionsTest extends TestCase
{
    public function test_no_slot_is_a_candidate_until_it_wants_a_connection(): void
    {
        $dispatch = new LeastConnections();

        self::assertFalse($dispatch->hasWaiting());
        self::assertSame([], $dispatch->candidates());

        $dispatch->want(1);

        self::assertTrue($dispatch->hasWaiting());
        self::assertSame([1], $dispatch->candidates());
    }

    public function test_the_waiting_slot_with_the_fewest_open_connections_comes_first_and_the_lower_slot_on_a_tie(): void
    {
        $dispatch = self::holding([0 => 3, 1 => 1, 2 => 2, 3 => 1]);

        foreach ([0, 1, 2, 3] as $slot) {
            $dispatch->want($slot);
        }

        self::assertSame([1, 3, 2, 0], $dispatch->candidates());
    }

    public function test_a_slot_that_does_not_want_one_is_passed_over_however_few_it_holds(): void
    {
        $dispatch = self::holding([0 => 5]);
        $dispatch->want(0);

        self::assertSame([0], $dispatch->candidates(), 'slot 1 holds none but has not asked');
    }

    public function test_a_dispatch_answers_the_want_and_counts_the_connection(): void
    {
        $dispatch = new LeastConnections();
        $dispatch->want(0);
        $dispatch->want(1);

        $dispatch->dispatched(0);

        self::assertSame([1], $dispatch->candidates(), 'slot 0 waits no more');

        $dispatch->want(0);

        self::assertSame([1, 0], $dispatch->candidates(), 'slot 0 holds one connection');
    }

    public function test_a_close_uncounts_a_connection_and_never_goes_below_zero(): void
    {
        $dispatch = self::holding([0 => 2, 1 => 1]);
        $dispatch->closed(0);
        $dispatch->closed(1);
        $dispatch->closed(1);
        $dispatch->want(0);
        $dispatch->want(1);

        self::assertSame([1, 0], $dispatch->candidates(), 'slot 0 holds one, slot 1 none');

        $dispatch->dispatched(1);
        $dispatch->want(1);

        self::assertSame([0, 1], $dispatch->candidates(), 'slot 1 holds one, not zero, after an extra close');
    }

    public function test_a_removed_slot_waits_no_more_and_holds_nothing(): void
    {
        $dispatch = self::holding([0 => 4, 1 => 2]);
        $dispatch->want(0);

        $dispatch->remove(0);

        self::assertFalse($dispatch->hasWaiting());

        $dispatch->want(0);
        $dispatch->want(1);

        self::assertSame([0, 1], $dispatch->candidates(), 'the restarted slot starts from none');
    }

    public function test_after_stop_no_slot_waits_and_a_want_is_ignored(): void
    {
        $dispatch = new LeastConnections();
        $dispatch->want(0);

        $dispatch->stop();

        self::assertFalse($dispatch->hasWaiting());

        $dispatch->want(1);

        self::assertFalse($dispatch->hasWaiting());
    }

    /**
     * @param array<int, int> $open slot => connections dispatched to it
     */
    private static function holding(array $open): LeastConnections
    {
        $dispatch = new LeastConnections();

        foreach ($open as $slot => $count) {
            for ($i = 0; $i < $count; $i++) {
                $dispatch->want($slot);
                $dispatch->dispatched($slot);
            }
        }

        return $dispatch;
    }
}
