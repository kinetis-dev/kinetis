<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol\Tests;

use InvalidArgumentException;
use Kinetis\McpProtocol\ElicitationAction;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ElicitationResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The form-mode elicitation subset of revision 2026-07-28: which
 * `requestedSchema` a server may send, and which client answer it accepts.
 */
final class ElicitationTest extends TestCase
{
    public function test_every_primitive_kind_is_admitted_and_sent_as_built(): void
    {
        $request = new ElicitationRequest('Configure the export', self::everyKind());

        self::assertSame([
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => 'Configure the export',
                'requestedSchema' => self::everyKind(),
            ],
        ], $request->toWire());
    }

    public function test_an_approval_schema_sends_its_empty_properties_as_an_object(): void
    {
        $request = new ElicitationRequest('Delete order 7?', ['type' => 'object', 'properties' => []]);

        self::assertSame(
            '{"method":"elicitation/create","params":{"mode":"form","message":"Delete order 7?","requestedSchema":{"type":"object","properties":{}}}}',
            json_encode($request->toWire(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedSchemas(): iterable
    {
        yield 'a top level that is not an object' => [['type' => 'array', 'properties' => []]];
        yield 'no properties' => [['type' => 'object']];
        yield 'a keyword outside the subset' => [['type' => 'object', 'properties' => [], 'additionalProperties' => false]];
        yield 'a nested object' => [['type' => 'object', 'properties' => [
            'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
        ]]];
        yield 'an array of numbers' => [['type' => 'object', 'properties' => [
            'scores' => ['type' => 'array', 'items' => ['type' => 'number']],
        ]]];
        yield 'an array of free strings' => [['type' => 'object', 'properties' => [
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]]];
        yield 'a property keyword outside the subset' => [['type' => 'object', 'properties' => [
            'code' => ['type' => 'string', 'pattern' => '^[A-Z]+$'],
        ]]];
        yield 'an unsupported string format' => [['type' => 'object', 'properties' => [
            'host' => ['type' => 'string', 'format' => 'hostname'],
        ]]];
        yield 'a required name that is not a property' => [['type' => 'object', 'properties' => [], 'required' => ['name']]];
        yield 'a required member that is not a list' => [['type' => 'object', 'properties' => [
            'name' => ['type' => 'string'],
        ], 'required' => ['first' => 'name']]];
        yield 'a $ref' => [['type' => 'object', 'properties' => ['name' => ['$ref' => '#/definitions/name']]]];
    }

    /**
     * @param array<string, mixed> $schema
     */
    #[DataProvider('refusedSchemas')]
    public function test_a_schema_outside_the_flat_primitive_subset_is_refused(array $schema): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ElicitationRequest('Asking', $schema);
    }

    public function test_an_accepted_answer_carries_its_checked_content(): void
    {
        $response = ElicitationResponse::fromWire((object) [
            'action' => 'accept',
            'content' => (object) [
                'name' => 'Ada',
                'copies' => 2.0,
                'ratio' => 0.5,
                'urgent' => true,
                'format' => 'csv',
                'colour' => '#00FF00',
                'columns' => ['id', 'total'],
                'sheets' => ['a'],
            ],
        ], new ElicitationRequest('Configure the export', self::everyKind()), 'export');

        self::assertTrue($response->accepted());
        self::assertSame([
            'name' => 'Ada',
            'copies' => 2,
            'ratio' => 0.5,
            'urgent' => true,
            'format' => 'csv',
            'colour' => '#00FF00',
            'columns' => ['id', 'total'],
            'sheets' => ['a'],
        ], $response->content);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusals(): iterable
    {
        yield 'decline' => ['decline'];
        yield 'cancel' => ['cancel'];
    }

    #[DataProvider('refusals')]
    public function test_a_declined_or_cancelled_answer_carries_no_content(string $action): void
    {
        $response = ElicitationResponse::fromWire(
            (object) ['action' => $action, 'content' => (object) ['name' => 42]],
            new ElicitationRequest('Configure the export', self::everyKind()),
            'export',
        );

        self::assertSame(ElicitationAction::from($action), $response->action);
        self::assertFalse($response->accepted());
        self::assertSame([], $response->content);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedAnswers(): iterable
    {
        yield 'not an object' => ['accept'];
        yield 'an unknown action' => [(object) ['action' => 'approve']];
        yield 'content that is not an object' => [(object) ['action' => 'accept', 'content' => ['Ada']]];
        yield 'a number where a string is asked' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 7]]];
        yield 'a string where a number is asked' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'copies' => '2']]];
        yield 'a fraction where an integer is asked' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'copies' => 2.5]]];
        yield 'a number outside its range' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'copies' => 11]]];
        yield 'a string outside its length' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'A']]];
        yield 'a value no enum offers' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'format' => 'xml']]];
        yield 'a selection no enum offers' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'columns' => ['id', 'secret']]]];
        yield 'too many selections' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'columns' => ['id', 'total', 'date']]]];
        yield 'an object value' => [(object) ['action' => 'accept', 'content' => (object) ['name' => (object) ['first' => 'Ada']]]];
        yield 'a property the request did not ask for' => [(object) ['action' => 'accept', 'content' => (object) ['name' => 'Ada', 'role' => 'admin']]];
        yield 'a missing required property' => [(object) ['action' => 'accept', 'content' => (object) []]];
    }

    #[DataProvider('refusedAnswers')]
    public function test_an_answer_the_schema_does_not_admit_is_invalid_params(mixed $answer): void
    {
        try {
            ElicitationResponse::fromWire($answer, new ElicitationRequest('Configure the export', self::everyKind()), 'export');
            self::fail('The answer was expected to be refused.');
        } catch (JsonRpcException $e) {
            self::assertSame(-32602, $e->rpcCode);
            self::assertStringContainsString('"export"', $e->getMessage());
        }
    }

    /**
     * One property of every kind the subset admits, `name` required.
     *
     * @return array<string, mixed>
     */
    private static function everyKind(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'title' => 'Name', 'minLength' => 2, 'maxLength' => 20, 'default' => 'Ada'],
                'copies' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'ratio' => ['type' => 'number', 'description' => 'Share', 'minimum' => 0, 'maximum' => 1.0],
                'urgent' => ['type' => 'boolean', 'default' => false],
                'email' => ['type' => 'string', 'format' => 'email'],
                'format' => ['type' => 'string', 'enum' => ['csv', 'json'], 'default' => 'csv'],
                'colour' => ['type' => 'string', 'oneOf' => [['const' => '#FF0000', 'title' => 'Red'], ['const' => '#00FF00', 'title' => 'Green']]],
                'columns' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string', 'enum' => ['id', 'total', 'date']], 'default' => ['id']],
                'sheets' => ['type' => 'array', 'items' => ['anyOf' => [['const' => 'a', 'title' => 'Sheet A'], ['const' => 'b', 'title' => 'Sheet B']]]],
            ],
            'required' => ['name'],
        ];
    }
}
