<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\AmphpAdapter\ServerConfig;
use Kinetis\AmphpAdapter\Supervisor;
use LogicException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

final class SupervisorTest extends TestCase
{
    /**
     * A child forked after the loop exists would share the parent's
     * driver and everything it watches, so the supervisor refuses to
     * fork at all.
     */
    public function test_it_refuses_to_fork_once_the_event_loop_exists(): void
    {
        EventLoop::getDriver();
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));
        $forked = false;

        $supervisor = new Supervisor(1, 1.0, static function () use (&$forked): int {
            $forked = true;

            return 0;
        });

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('event loop was started before the supervisor forked');
            $supervisor->run($listener);
        } finally {
            self::assertFalse($forked);
            self::assertSame([], $supervisor->childPids());
        }
    }

    public function test_it_binds_the_configured_address(): void
    {
        $listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));

        self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', (string) stream_socket_get_name($listener, false));
    }
}
