<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use InvalidArgumentException;
use Kinetis\Http\ServerEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerEventTest extends TestCase
{
    public function test_data_alone_is_one_data_line_and_a_blank_line(): void
    {
        self::assertSame("data: {\"a\":1}\n\n", new ServerEvent('{"a":1}')->encode());
    }

    public function test_every_line_ending_starts_its_own_data_line(): void
    {
        self::assertSame(
            "data: one\ndata: two\ndata: three\ndata: four\ndata: \n\n",
            new ServerEvent("one\r\ntwo\rthree\nfour\n")->encode(),
        );
    }

    public function test_empty_data_still_dispatches_an_event(): void
    {
        self::assertSame("data: \n\n", new ServerEvent('')->encode());
    }

    public function test_every_field_is_written_before_the_data(): void
    {
        $event = new ServerEvent("a\nb", event: 'order.updated', id: '42', retry: 3000, comment: 'replayed');

        self::assertSame(
            ": replayed\nevent: order.updated\nid: 42\nretry: 3000\ndata: a\ndata: b\n\n",
            $event->encode(),
        );
    }

    public function test_an_empty_id_is_written_so_it_resets_the_last_event_id(): void
    {
        self::assertSame("id: \ndata: x\n\n", new ServerEvent('x', id: '')->encode());
    }

    /**
     * @return iterable<string, array{array<string, string|int>, string}>
     */
    public static function invalidFields(): iterable
    {
        foreach (['event', 'id', 'comment'] as $field) {
            yield "{$field} with LF" => [[$field => "a\nb"], "{$field} must not contain CR or LF"];
            yield "{$field} with CR" => [[$field => "a\rb"], "{$field} must not contain CR or LF"];
        }

        yield 'id with NUL' => [['id' => "a\0b"], 'id must not contain NUL'];
        yield 'negative retry' => [['retry' => -1], 'retry must not be negative'];
    }

    /**
     * @param array<string, string|int> $fields
     */
    #[DataProvider('invalidFields')]
    public function test_a_field_that_would_break_the_frame_is_rejected(array $fields, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ServerEvent('x', ...$fields);
    }
}
