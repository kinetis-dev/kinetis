<?php

declare(strict_types=1);

namespace Kinetis\Tests\Runtime;

use Kinetis\Runtime\SapiResponseWriter;
use PHPUnit\Framework\TestCase;

/**
 * The CLI SAPI never marks a connection aborted, so the departure path
 * (`connection_aborted()`) is proven against the real SAPIs by the FPM
 * and FrankenPHP conformance suites; here, what the writer does with an
 * output buffer.
 */
final class SapiResponseWriterTest extends TestCase
{
    /**
     * An open output buffer would otherwise hold the bytes until the
     * script ends: each write is pushed through it as the write returns.
     */
    public function test_each_write_is_flushed_through_an_open_output_buffer_at_once(): void
    {
        $writer = new SapiResponseWriter();
        /** @var list<string> $flushed */
        $flushed = [];
        $held = '';

        ob_start(static function (string $buffer, int $phase) use (&$flushed, &$held): string {
            if (($phase & PHP_OUTPUT_HANDLER_FLUSH) !== 0) {
                $flushed[] = $buffer;
            } else {
                $held .= $buffer;
            }

            return '';
        });

        try {
            $writer->write('data: 1');
            $afterFirst = $flushed;
            $writer->write("\n\n");
        } finally {
            ob_end_clean();
        }

        self::assertSame(['data: 1'], $afterFirst, 'the first write left the buffer before the second began');
        self::assertSame(['data: 1', "\n\n"], $flushed);
        self::assertSame('', $held, 'nothing was left waiting in the buffer');
    }
}
