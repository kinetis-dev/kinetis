<?php

declare(strict_types=1);

namespace Kinetis\ProcessSupervisor\Tests;

use Closure;
use Fiber;
use Kinetis\ProcessSupervisor\DispatchChannel;
use LogicException;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use RuntimeException;
use Socket;
use Throwable;

/**
 * A server process's channel over a real socket pair, with this test
 * playing the supervisor: it reads what the channel writes and sends it
 * real TCP connections as descriptors.
 */
final class DispatchChannelTest extends TestCase
{
    /** @var resource the supervisor's end of the channel */
    private $supervisor;

    private Socket $supervisorSocket;

    private DispatchChannel $channel;

    /** @var resource */
    private $listener;

    /** How often the channel reported the supervisor's end closed. */
    private int $peerGone = 0;

    #[\Override]
    protected function setUp(): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->supervisor, $channel] = $pair;
        stream_set_timeout($this->supervisor, 2);
        $this->supervisorSocket = socket_import_stream($this->supervisor) ?: throw new LogicException('not a socket');
        $this->channel = new DispatchChannel($channel, function (): void {
            $this->peerGone++;
        });

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $this->listener = $listener;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->channel->close();
        unset($this->supervisorSocket);
        fclose($this->supervisor);
        fclose($this->listener);
    }

    public function test_accept_asks_for_one_connection_and_returns_the_one_it_is_sent(): void
    {
        $accepted = $this->acceptInFiber();
        self::wait(0.01);

        self::assertSame(DispatchChannel::WANT, $this->readAll());
        self::assertTrue($this->channel->isAccepting());

        $client = $this->dispatch();
        $connection = $accepted();

        self::assertIsResource($connection);
        self::assertFalse($this->channel->isAccepting());
        self::assertSame(stream_socket_get_name($client, false), stream_socket_get_name($connection, true));

        fwrite($client, 'ping');
        self::assertSame('ping', fread($connection, 4));
        self::assertSame('', $this->readAll(), 'nothing more is reported while the connection is open');
    }

    public function test_a_closed_connection_is_reported_with_one_byte(): void
    {
        $this->channel->closed();

        self::assertSame(DispatchChannel::CLOSED, $this->readAll());
    }

    public function test_only_one_accept_may_wait_at_a_time(): void
    {
        $this->acceptInFiber();
        self::wait(0.01);

        $this->expectException(LogicException::class);
        $this->channel->accept();
    }

    public function test_close_resolves_a_waiting_accept_with_null_and_closes_the_channel(): void
    {
        $accepted = $this->acceptInFiber();
        self::wait(0.01);
        $this->readAll();

        $this->channel->close();

        self::assertNull($accepted());
        self::assertTrue($this->channel->isClosed());
        self::assertSame('', (string) fread($this->supervisor, 1));
        self::assertTrue(feof($this->supervisor), 'the supervisor sees the channel end');
        self::assertNull($this->channel->accept(), 'a closed channel accepts nothing');
        self::assertSame(0, $this->peerGone, 'closing this end is not the supervisor leaving');
    }

    public function test_the_supervisor_closing_its_end_resolves_a_waiting_accept_with_null(): void
    {
        $accepted = $this->acceptInFiber();
        self::wait(0.01);

        unset($this->supervisorSocket);
        fclose($this->supervisor);
        $this->supervisor = fopen('php://memory', 'r');

        self::assertNull($accepted());
        self::assertTrue($this->channel->isClosed());
        self::assertSame(1, $this->peerGone, 'the owner is told once that the supervisor is gone');
    }

    public function test_an_aborted_accept_leaves_its_want_for_the_next_accept(): void
    {
        $first = $this->acceptInFiber();
        self::wait(0.01);
        self::assertSame(DispatchChannel::WANT, $this->readAll());

        $this->channel->abortAccept(new RuntimeException('aborted'));

        try {
            $first();
            self::fail('The aborted accept returned.');
        } catch (RuntimeException $e) {
            self::assertSame('aborted', $e->getMessage());
        }

        $client = $this->dispatch();
        $connection = $this->acceptInFiber()();

        self::assertIsResource($connection);
        self::assertSame(stream_socket_get_name($client, false), stream_socket_get_name($connection, true));
        self::assertSame('', $this->readAll(), 'the second accept sent no second want');
    }

    public function test_a_connection_byte_without_a_descriptor_is_reported_closed_and_another_is_wanted(): void
    {
        $accepted = $this->acceptInFiber();
        self::wait(0.01);
        $this->readAll();

        fwrite($this->supervisor, DispatchChannel::CONNECTION);
        self::wait(0.01);

        self::assertSame(DispatchChannel::CLOSED . DispatchChannel::WANT, $this->readAll());

        $client = $this->dispatch();
        $connection = $accepted();
        self::assertIsResource($connection);
        self::assertSame(stream_socket_get_name($client, false), stream_socket_get_name($connection, true));
        self::assertSame(0, $this->peerGone, 'a connection not installed here leaves the supervisor in place');
    }

    /**
     * Starts an accept on its own Fiber.
     *
     * @return Closure(): mixed waits for that accept and returns its
     *     result, or rethrows what it threw
     */
    private function acceptInFiber(): Closure
    {
        $outcome = null;
        $done = null;
        $fiber = new Fiber(function () use (&$outcome, &$done): void {
            try {
                $outcome = [true, $this->channel->accept()];
            } catch (Throwable $e) {
                $outcome = [false, $e];
            }

            $done?->resume();
        });
        $fiber->start();

        return static function () use (&$outcome, &$done): mixed {
            if ($outcome === null) {
                $done = EventLoop::getSuspension();
                $timeout = EventLoop::delay(2, static fn () => $done->throw(new RuntimeException('The accept did not finish.')));

                try {
                    $done->suspend();
                } finally {
                    EventLoop::cancel($timeout);
                }
            }

            [$returned, $value] = $outcome;

            if (!$returned) {
                throw $value;
            }

            return $value;
        };
    }

    private static function wait(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $suspension->resume());
        $suspension->suspend();
    }

    /**
     * Accepts a TCP connection and sends it to the channel under test, as
     * the supervisor does, keeping no copy of its own.
     *
     * @return resource the client's end
     */
    private function dispatch()
    {
        $client = stream_socket_client('tcp://' . stream_socket_get_name($this->listener, false));
        self::assertIsResource($client);
        $connection = stream_socket_accept($this->listener);
        self::assertIsResource($connection);

        self::assertSame(1, socket_sendmsg($this->supervisorSocket, [
            'iov' => [DispatchChannel::CONNECTION],
            'control' => [['level' => \SOL_SOCKET, 'type' => \SCM_RIGHTS, 'data' => [$connection]]],
        ]));
        fclose($connection);

        return $client;
    }

    /** What the channel under test has written so far. */
    private function readAll(): string
    {
        stream_set_blocking($this->supervisor, false);

        try {
            return (string) fread($this->supervisor, 64);
        } finally {
            stream_set_blocking($this->supervisor, true);
        }
    }
}
