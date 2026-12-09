<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Container\RequestScope;
use Psr\Http\Message\ResponseInterface;

/**
 * A static handoff recording, in order, what each streamed request did
 * (dispatch, emission, disposal), plus the RequestScope each one ran on
 * and how many collection cycles the Kernel had forced by the time
 * disposal happened. Enough for a test to assert that disposal follows
 * emission, that collection follows disposal, and that a released scope
 * belongs to one request only.
 */
final class StreamProbe
{
    /** @var list<string> */
    public static array $events = [];

    /** @var list<RequestScope> */
    public static array $scopes = [];

    public static ?int $collectionsAtDisposal = null;

    /**
     * The streamed response a middleware took delivery of and did not
     * hand on, kept so a test can settle it after the fact and prove
     * that releases nothing a second time.
     */
    public static ?ResponseInterface $displaced = null;

    /**
     * A previous test's objects can sit in a reference cycle until a
     * collection runs. Forcing one here means a destructor from an
     * earlier request runs before the one being set up starts recording.
     */
    public static function reset(): void
    {
        self::$scopes = [];
        \gc_collect_cycles();

        self::$events = [];
        self::$collectionsAtDisposal = null;
        self::$displaced = null;
        $GLOBALS['kinetisGcCollectCyclesCallCount'] = 0;
    }

    /**
     * The gc_collect_cycles() spy's own counter; see
     * Fixtures/gc_collect_cycles_spy.php.
     */
    public static function collections(): int
    {
        return (int) ($GLOBALS['kinetisGcCollectCyclesCallCount'] ?? 0);
    }
}
