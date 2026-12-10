<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\StreamException;
use Kinetis\AmphpAdapter\CoalescingWritableStream;
use Kinetis\AmphpAdapter\Tests\Fixtures\RecordingWritableStream;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\delay;

final class CoalescingWritableStreamTest extends TestCase
{
    public function test_writes_made_in_a_row_leave_in_one_write_once_the_writer_yields(): void
    {
        $socket = new RecordingWritableStream();
        $stream = new CoalescingWritableStream($socket);

        $stream->write("HTTP/1.1 200 OK\r\n\r\n");
        $stream->write('');
        $stream->write('hello');

        self::assertSame([], $socket->writes, 'nothing is sent while the writer runs');

        delay(0);

        self::assertSame(["HTTP/1.1 200 OK\r\n\r\nhello"], array_column($socket->writes, 1));
    }

    public function test_a_failed_queued_flush_closes_the_connection_and_is_thrown_by_the_next_write_and_end(): void
    {
        $failure = new StreamException('Connection reset by peer');
        $socket = new RecordingWritableStream(failure: $failure);
        $stream = new CoalescingWritableStream($socket);

        $stream->write('response');
        delay(0);

        self::assertTrue($socket->isClosed());
        self::assertFalse($stream->isWritable());

        foreach ([static fn () => $stream->write('next'), $stream->end(...)] as $call) {
            try {
                $call();
                self::fail('The failed flush was not reported.');
            } catch (StreamException $e) {
                self::assertSame($failure, $e);
            }
        }
    }

    public function test_awaiting_the_flush_waits_for_queued_bytes_and_never_for_a_failed_or_idle_stream(): void
    {
        $slow = new RecordingWritableStream(latency: 0.05);
        $stream = new CoalescingWritableStream($slow);
        $stream->write('response');
        $stream->awaitFlushed();

        self::assertSame('response', $slow->bytes());

        $failing = new CoalescingWritableStream(new RecordingWritableStream(failure: new StreamException('Broken pipe')));
        $failing->write('response');
        $failing->awaitFlushed();
        $failing->awaitFlushed();

        self::assertFalse($failing->isWritable());
    }

    public function test_a_write_that_reaches_the_threshold_is_written_by_the_writer_and_throws_its_failure(): void
    {
        $failure = new StreamException('Broken pipe');
        $stream = new CoalescingWritableStream(new RecordingWritableStream(failure: $failure));

        try {
            $stream->write(str_repeat('x', CoalescingWritableStream::FLUSH_THRESHOLD));
            self::fail('The failed write did not throw.');
        } catch (StreamException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function test_close_sends_what_was_accepted_first_and_later_writes_throw(): void
    {
        $socket = new RecordingWritableStream();
        $stream = new CoalescingWritableStream($socket);

        $stream->write('last frame');
        $stream->close();

        self::assertFalse($socket->isClosed(), 'the accepted bytes are still queued');
        self::assertFalse($stream->isWritable());

        delay(0);

        self::assertSame('last frame', $socket->bytes());
        self::assertTrue($socket->isClosed());
        self::assertTrue($stream->isClosed());

        $this->expectException(ClosedException::class);
        $stream->write('after close');
    }

    public function test_end_writes_what_is_buffered_before_ending_and_later_writes_throw(): void
    {
        $socket = new RecordingWritableStream();
        $stream = new CoalescingWritableStream($socket);

        $stream->write('a');
        $stream->write('b');
        $stream->end();

        self::assertSame(['ab'], array_column($socket->writes, 1));
        self::assertTrue($socket->ended);

        $this->expectException(ClosedException::class);
        $stream->write('after end');
    }

    public function test_a_writer_waits_for_a_queued_flush_the_connection_has_not_taken(): void
    {
        $socket = new RecordingWritableStream(latency: 0.1);
        $stream = new CoalescingWritableStream($socket);

        $stream->write('first response');
        delay(0);

        self::assertSame([], $socket->writes, 'the queued flush is waiting for the connection');

        $second = async(static fn () => $stream->write('second response'));
        delay(0.05);

        self::assertFalse($second->isComplete(), 'the next write waits instead of queueing a second flush');

        $second->await();
        delay(0.15);

        self::assertSame(['first response', 'second response'], array_column($socket->writes, 1));
    }
}
