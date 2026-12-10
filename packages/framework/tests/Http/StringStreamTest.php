<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use InvalidArgumentException;
use Kinetis\Http\Exception\StreamException;
use Kinetis\Http\StringStream;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class StringStreamTest extends TestCase
{
    public function test_reads_from_the_cursor_and_reports_the_end(): void
    {
        $stream = new StringStream('hello world');

        self::assertTrue($stream->isReadable());
        self::assertTrue($stream->isWritable());
        self::assertTrue($stream->isSeekable());
        self::assertSame(11, $stream->getSize());
        self::assertSame(0, $stream->tell());
        self::assertFalse($stream->eof());
        self::assertSame('hello', $stream->read(5));
        self::assertSame(5, $stream->tell());
        self::assertSame(' world', $stream->getContents());
        self::assertTrue($stream->eof());
        self::assertSame('', $stream->read(5));
        self::assertSame('', $stream->getContents());
    }

    public function test_an_empty_stream_is_at_its_end(): void
    {
        $stream = new StringStream();

        self::assertSame(0, $stream->getSize());
        self::assertTrue($stream->eof());
        self::assertSame('', $stream->read(8_192));
        self::assertSame('', (string) $stream);
    }

    public function test_seeks_from_each_origin_and_refuses_out_of_range_targets(): void
    {
        $stream = new StringStream('abcdef');

        $stream->seek(2);
        self::assertSame('c', $stream->read(1));
        $stream->seek(1, SEEK_CUR);
        self::assertSame('e', $stream->read(1));
        $stream->seek(-2, SEEK_END);
        self::assertSame('ef', $stream->getContents());
        $stream->rewind();
        self::assertSame(0, $stream->tell());

        foreach ([[-1, SEEK_SET], [7, SEEK_SET], [1, SEEK_END], [-1, SEEK_CUR]] as [$offset, $whence]) {
            try {
                $stream->seek($offset, $whence);
                self::fail("seek({$offset}, {$whence}) was accepted");
            } catch (StreamException) {
                self::assertSame(0, $stream->tell(), 'a refused seek leaves the cursor where it was');
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $stream->seek(0, 99);
    }

    public function test_a_write_overwrites_from_the_cursor_and_extends_past_the_end(): void
    {
        $stream = new StringStream('abcdef');

        $stream->seek(4);
        self::assertSame(3, $stream->write('XYZ'));
        self::assertSame(7, $stream->tell());
        self::assertSame(7, $stream->getSize());
        $stream->seek(1);
        self::assertSame(1, $stream->write('-'));
        $stream->rewind();
        self::assertSame('a-cdXYZ', $stream->getContents());
    }

    /**
     * The cast PSR-7 defines (the whole stream, read to its end) and the
     * cursor where that leaves it, so a write after a cast appends.
     */
    public function test_a_string_cast_returns_everything_and_leaves_the_cursor_at_the_end(): void
    {
        $stream = new StringStream('body');
        $stream->read(2);

        self::assertSame('body', (string) $stream);
        self::assertSame(4, $stream->tell());
        self::assertSame('body', (string) $stream);

        $stream->write('!');
        self::assertSame('body!', (string) $stream);
    }

    public function test_detach_returns_null_and_leaves_the_stream_unusable(): void
    {
        $stream = new StringStream('secret');

        self::assertNull($stream->detach());
        self::assertFalse($stream->isReadable());
        self::assertFalse($stream->isWritable());
        self::assertFalse($stream->isSeekable());
        self::assertNull($stream->getSize());
        self::assertTrue($stream->eof());
        self::assertSame('', (string) $stream);
        self::assertSame([], $stream->getMetadata());

        foreach ([
            static fn () => $stream->read(1),
            static fn () => $stream->write('x'),
            static fn () => $stream->tell(),
            static fn () => $stream->seek(0),
            static fn () => $stream->getContents(),
        ] as $operation) {
            try {
                $operation();
                self::fail('an operation on a detached stream succeeded');
            } catch (StreamException) {
                // expected
            }
        }
    }

    public function test_close_detaches(): void
    {
        $stream = new StringStream('x');
        $stream->close();

        self::assertNull($stream->getSize());
        self::assertSame('', (string) $stream);
    }

    public function test_metadata_is_empty(): void
    {
        $stream = new StringStream('x');

        self::assertSame([], $stream->getMetadata());
        self::assertNull($stream->getMetadata('uri'));
        self::assertNull($stream->getMetadata('seekable'));
    }

    public function test_a_negative_read_length_is_refused(): void
    {
        $this->expectException(StreamException::class);

        (new StringStream('x'))->read(-1);
    }

    /**
     * The same script of operations against a Nyholm `php://memory`
     * stream, the body this class replaces, answers identically.
     *
     * @param list<array{string, list<mixed>}> $script
     */
    #[DataProvider('scripts')]
    public function test_behaves_like_a_memory_stream(array $script): void
    {
        self::assertSame(
            self::play(Stream::create('seed'), $script),
            self::play(new StringStream('seed'), $script),
        );
    }

    /**
     * @return iterable<string, array{list<array{string, list<mixed>}>}>
     */
    public static function scripts(): iterable
    {
        yield 'cast then append' => [[['__toString', []], ['write', ['+']], ['__toString', []], ['tell', []]]];
        yield 'append at end after seek' => [[['seek', [0, SEEK_END]], ['write', ['ed']], ['rewind', []], ['getContents', []]]];
        yield 'overwrite at start' => [[['write', ['XY']], ['tell', []], ['getContents', []], ['__toString', []]]];
        yield 'read twice' => [[['__toString', []], ['__toString', []], ['rewind', []], ['read', [2]], ['read', [10]], ['getSize', []]]];
    }

    /**
     * @param list<array{string, list<mixed>}> $script
     * @return list<mixed>
     */
    private static function play(StreamInterface $stream, array $script): array
    {
        $results = [];

        foreach ($script as [$method, $arguments]) {
            $results[] = $stream->{$method}(...$arguments);
        }

        return $results;
    }
}
