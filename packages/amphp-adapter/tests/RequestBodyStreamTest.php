<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Amp\ByteStream\ReadableIterableStream;
use Kinetis\AmphpAdapter\RequestBodyStream;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RequestBodyStreamTest extends TestCase
{
    public function test_reads_split_and_join_the_chunks_the_client_sent(): void
    {
        $stream = self::stream(['abc', 'defg']);

        self::assertFalse($stream->eof());
        self::assertSame('ab', $stream->read(2));
        self::assertSame('c', $stream->read(5), 'a read never spans two chunks');
        self::assertFalse($stream->isFullyRead());
        self::assertSame('defg', $stream->read(10));
        self::assertFalse($stream->eof(), 'the end is known only once a read reaches it');
        self::assertSame('', $stream->read(10));
        self::assertTrue($stream->eof());
        self::assertTrue($stream->isFullyRead());
    }

    public function test_get_contents_and_a_cast_read_whatever_is_left(): void
    {
        $stream = self::stream(['hello ', 'world']);
        self::assertSame('he', $stream->read(2));

        self::assertSame('llo world', $stream->getContents());
        self::assertSame('', (string) $stream);
        self::assertSame('hello world', (string) self::stream(['hello ', 'world']));
    }

    public function test_an_empty_body_ends_on_the_first_read(): void
    {
        $stream = self::stream([]);

        self::assertSame('', $stream->read(1));
        self::assertTrue($stream->isFullyRead());
        self::assertSame('', $stream->read(0));
    }

    public function test_it_is_read_only_and_unseekable(): void
    {
        $stream = self::stream(['x']);

        self::assertTrue($stream->isReadable());
        self::assertFalse($stream->isWritable());
        self::assertFalse($stream->isSeekable());
        self::assertNull($stream->getSize());
        self::assertSame([], $stream->getMetadata());
        self::assertNull($stream->getMetadata('uri'));

        foreach ([static fn () => $stream->write('y'), $stream->rewind(...), static fn () => $stream->seek(0), $stream->tell(...)] as $refused) {
            try {
                $refused();
                self::fail('expected a refusal');
            } catch (RuntimeException) {
                // refused
            }
        }
    }

    public function test_a_detached_stream_reads_nothing(): void
    {
        $stream = self::stream(['abc']);
        $stream->close();

        self::assertFalse($stream->isReadable());
        self::assertTrue($stream->eof());
        self::assertFalse($stream->isFullyRead(), 'the client\'s bytes were never read');
        $this->expectException(RuntimeException::class);
        $stream->read(1);
    }

    /**
     * @param list<string> $chunks
     */
    private static function stream(array $chunks): RequestBodyStream
    {
        return new RequestBodyStream(new ReadableIterableStream($chunks));
    }
}
