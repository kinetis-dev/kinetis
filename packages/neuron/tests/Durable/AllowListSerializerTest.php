<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Durable\AllowListSerializer;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

final class AllowListSerializerTest extends TestCase
{
    protected function setUp(): void
    {
        Wakes::$ran = [];
    }

    public function test_neuron_and_listed_application_values_round_trip(): void
    {
        $serializer = new AllowListSerializer([ListedValue::class]);
        $value = [
            'response' => new ProviderResponse(new AssistantMessage('hi')),
            'mine' => new ListedValue(),
            'status' => WorkflowStatus::Suspended,
            'at' => new \DateTimeImmutable('2026-12-23 10:00:00'),
        ];

        self::assertEquals($value, $serializer->unserialize($serializer->serialize($value)));
        self::assertFalse($serializer->unserialize($serializer->serialize(false)));
        self::assertNull($serializer->unserialize($serializer->serialize(null)));
    }

    public function test_an_unlisted_class_is_refused_and_never_runs(): void
    {
        $this->assertRefused(new Wakes());
        self::assertSame([], Wakes::$ran, 'no magic method of the unlisted class ran');
    }

    public function test_an_unlisted_class_inside_a_memoized_value_is_refused(): void
    {
        $memo = new ProviderResponse(new AssistantMessage('hi')->addMetadata('deep', ['list' => [new Wakes()]]));

        $this->assertRefused($memo);
        self::assertSame([], Wakes::$ran);
    }

    public function test_an_unlisted_class_in_a_private_property_is_refused(): void
    {
        $this->assertRefused(new PrivateHolder(new Wakes()), new AllowListSerializer([PrivateHolder::class]));
    }

    public function test_corrupt_bytes_and_self_referencing_arrays_are_refused(): void
    {
        $serializer = new AllowListSerializer();

        try {
            $serializer->unserialize('not serialized');
            self::fail('corrupt bytes must be refused');
        } catch (PersistenceException) {
        }

        $cycle = [];
        $cycle[0] = &$cycle;
        $this->expectException(PersistenceException::class);
        $serializer->unserialize(serialize($cycle));
    }

    private function assertRefused(mixed $value, ?AllowListSerializer $serializer = null): void
    {
        $serializer ??= new AllowListSerializer();

        try {
            $serializer->unserialize(serialize($value));
            self::fail('a value naming an unlisted class must be refused');
        } catch (PersistenceException $e) {
            self::assertStringContainsString(Wakes::class, $e->getMessage());
        }
    }
}

final class ListedValue
{
    public array $data = ['k' => 'v'];
}

final class PrivateHolder
{
    public function __construct(private readonly object $held) {}

    public function held(): object
    {
        return $this->held;
    }
}

final class Wakes
{
    /** @var list<string> */
    public static array $ran = [];

    public function __wakeup(): void
    {
        self::$ran[] = '__wakeup';
    }
}
