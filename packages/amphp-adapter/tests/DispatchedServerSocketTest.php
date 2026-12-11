<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Socket\PendingAcceptError;
use Amp\Socket\ResourceSocket;
use Amp\Socket\ServerSocket;
use Closure;
use Kinetis\AmphpAdapter\DispatchedServerSocket;
use Kinetis\AmphpAdapter\DispatchedServerSocketFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

use function Amp\async;
use function Amp\delay;

/**
 * A server process's socket over a real channel, with this test playing
 * the supervisor: it reads what the socket writes and sends it real TCP
 * connections as descriptors.
 */
final class DispatchedServerSocketTest extends TestCase
{
    /** @var resource the supervisor's end of the channel */
    private $supervisor;

    private Socket $supervisorSocket;

    private ServerSocket $server;

    /** @var resource */
    private $listener;

    #[\Override]
    protected function setUp(): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->supervisor, $channel] = $pair;
        stream_set_timeout($this->supervisor, 2);
        $this->supervisorSocket = socket_import_stream($this->supervisor) ?: throw new \LogicException('not a socket');
        $this->server = (new DispatchedServerSocketFactory($channel))->listen('127.0.0.1:8080');

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $this->listener = $listener;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->server->close();
        unset($this->supervisorSocket);
        fclose($this->supervisor);
        fclose($this->listener);
    }

    public function test_it_names_the_address_the_server_was_given(): void
    {
        self::assertSame('127.0.0.1:8080', $this->server->getAddress()->toString());
    }

    public function test_accept_asks_for_one_connection_and_returns_the_one_it_is_sent(): void
    {
        $accepted = async($this->server->accept(...));
        delay(0.01);

        self::assertSame(DispatchedServerSocket::WANT, $this->readAll());

        $client = $this->dispatch();
        $connection = $accepted->await();

        self::assertInstanceOf(ResourceSocket::class, $connection);
        self::assertSame(stream_socket_get_name($client, false), $connection->getRemoteAddress()->toString());

        fwrite($client, 'ping');
        self::assertSame('ping', $connection->read());
        $connection->write('pong');
        self::assertSame('pong', fread($client, 4));
        self::assertSame('', $this->readAll(), 'nothing more is reported while the connection is open');
    }

    /**
     * @return iterable<string, array{Closure(ResourceSocket, resource): void}>
     */
    public static function closings(): iterable
    {
        yield 'the server closes it' => [static function (ResourceSocket $connection): void {
            $connection->close();
        }];

        yield 'the client closes it' => [static function (ResourceSocket $connection, $client): void {
            fclose($client);
            self::assertNull($connection->read());
        }];

        yield 'the client resets it' => [static function (ResourceSocket $connection, $client): void {
            $socket = socket_import_stream($client) ?: throw new \LogicException('not a socket');
            socket_set_option($socket, \SOL_SOCKET, \SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
            unset($socket);
            fclose($client);

            try {
                $connection->read();
            } catch (\Throwable) {
                // A reset fails the read; the connection closes either way.
            }
        }];
    }

    /**
     * @param Closure(ResourceSocket, resource): void $close
     */
    #[DataProvider('closings')]
    public function test_a_connection_that_closes_is_reported_closed_once(Closure $close): void
    {
        $accepted = async($this->server->accept(...));
        delay(0.01);
        $this->readAll();
        $client = $this->dispatch();
        $connection = $accepted->await();
        self::assertInstanceOf(ResourceSocket::class, $connection);

        $close($connection, $client);
        delay(0.01);
        $connection->close();

        self::assertSame(DispatchedServerSocket::CLOSED, $this->readAll());
    }

    public function test_only_one_accept_may_wait_at_a_time(): void
    {
        async($this->server->accept(...))->ignore();
        delay(0.01);

        $this->expectException(PendingAcceptError::class);
        $this->server->accept();
    }

    public function test_close_resolves_a_waiting_accept_with_null_and_closes_the_channel(): void
    {
        $accepted = async($this->server->accept(...));
        delay(0.01);
        $this->readAll();
        $closed = false;
        $this->server->onClose(static function () use (&$closed): void {
            $closed = true;
        });

        $this->server->close();

        self::assertNull($accepted->await());
        self::assertTrue($this->server->isClosed());
        delay(0);
        self::assertTrue($closed, 'onClose ran');
        self::assertSame('', (string) fread($this->supervisor, 1));
        self::assertTrue(feof($this->supervisor), 'the supervisor sees the channel end');
        self::assertNull($this->server->accept(), 'a closed socket accepts nothing');
    }

    public function test_the_supervisor_closing_its_end_resolves_a_waiting_accept_with_null(): void
    {
        $accepted = async($this->server->accept(...));
        delay(0.01);

        unset($this->supervisorSocket);
        fclose($this->supervisor);
        $this->supervisor = fopen('php://memory', 'r');

        self::assertNull($accepted->await());
        self::assertTrue($this->server->isClosed());
    }

    public function test_a_cancelled_accept_leaves_its_want_for_the_next_accept(): void
    {
        $cancellation = new DeferredCancellation();
        $first = async(fn () => $this->server->accept($cancellation->getCancellation()));
        delay(0.01);
        self::assertSame(DispatchedServerSocket::WANT, $this->readAll());

        $cancellation->cancel();

        try {
            $first->await();
            self::fail('The cancelled accept returned.');
        } catch (CancelledException) {
        }

        $client = $this->dispatch();
        $second = async($this->server->accept(...));
        $connection = $second->await();

        self::assertInstanceOf(ResourceSocket::class, $connection);
        self::assertSame(stream_socket_get_name($client, false), $connection->getRemoteAddress()->toString());
        self::assertSame('', $this->readAll(), 'the second accept sent no second want');
    }

    public function test_a_connection_byte_without_a_descriptor_is_reported_closed_and_another_is_wanted(): void
    {
        $accepted = async($this->server->accept(...));
        delay(0.01);
        $this->readAll();

        fwrite($this->supervisor, DispatchedServerSocket::CONNECTION);
        delay(0.01);

        self::assertSame(DispatchedServerSocket::CLOSED . DispatchedServerSocket::WANT, $this->readAll());

        $client = $this->dispatch();
        $connection = $accepted->await();
        self::assertInstanceOf(ResourceSocket::class, $connection);
        self::assertSame(stream_socket_get_name($client, false), $connection->getRemoteAddress()->toString());
    }

    /**
     * Accepts a TCP connection and sends it to the socket under test, as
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
            'iov' => [DispatchedServerSocket::CONNECTION],
            'control' => [['level' => \SOL_SOCKET, 'type' => \SCM_RIGHTS, 'data' => [$connection]]],
        ]));
        fclose($connection);

        return $client;
    }

    /** What the socket under test has written so far. */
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
