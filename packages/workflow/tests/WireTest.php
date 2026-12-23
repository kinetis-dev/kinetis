<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests;

use InvalidArgumentException;
use Kinetis\Workflow\Internal\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class WireTest extends TestCase
{
    public function test_a_json_value_encodes_to_text_that_decodes_identical(): void
    {
        $value = ['total' => 4.0, 'items' => [1, 'two', null, true], 'nested' => ['é' => []]];

        $json = Wire::encode($value, 'The value');

        self::assertSame($value, Wire::decode($json));
        self::assertStringContainsString('4.0', $json);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notJson(): iterable
    {
        yield 'an object' => [new stdClass()];
        yield 'an object in an array' => [['at' => new stdClass()]];
        yield 'NAN' => [NAN];
        yield 'invalid UTF-8' => ["\xB1\x31"];
        yield 'a closure' => [static fn (): int => 1];
    }

    #[DataProvider('notJson')]
    public function test_anything_else_is_refused_without_the_value(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Step "x"\'s result must be a JSON value');

        Wire::encode($value, 'Step "x"\'s result');
    }

    public function test_run_ids_and_workflow_names_follow_their_grammars(): void
    {
        Wire::assertRunId('order:42');
        Wire::assertRunId('42');
        Wire::assertWorkflowName('order.fulfil');

        foreach (['', '-x', 'a b', str_repeat('a', 129)] as $bad) {
            try {
                Wire::assertRunId($bad);
                self::fail("\"{$bad}\" was accepted as a run id.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->expectException(InvalidArgumentException::class);
        Wire::assertWorkflowName('42');
    }

    public function test_a_name_is_non_empty_utf8_of_at_most_191_characters(): void
    {
        Wire::assertName(str_repeat('é', 191), 'A step name');

        $this->expectException(InvalidArgumentException::class);
        Wire::assertName(str_repeat('é', 192), 'A step name');
    }

    public function test_a_failure_message_is_substituted_to_utf8_and_cut_to_2048_bytes_on_a_character_boundary(): void
    {
        self::assertSame('short é', Wire::failureMessage('short é'));
        self::assertSame("a \u{FFFD} b", Wire::failureMessage("a \xFF b"));
        self::assertSame(str_repeat('a', 2048), Wire::failureMessage(str_repeat('a', 3000)));

        // 2048 bytes would end one byte into the 683rd "€".
        $cut = Wire::failureMessage('a' . str_repeat('€', 1000));
        self::assertSame('a' . str_repeat('€', 682), $cut);
        self::assertSame($cut, Wire::failureMessage($cut));
    }
}
