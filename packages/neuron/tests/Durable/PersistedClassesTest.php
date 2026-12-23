<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Durable\AllowListSerializer;
use Kinetis\Neuron\Durable\DurableAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\ApprovalAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Neuron\Tests\Fixtures\Durable\ForkingAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\ToolAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\WaitingAgent;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * Runs the agent paths Kinetis supports durably and records every record
 * and message Neuron serializes. AllowListSerializer must decode each of
 * them, and every class they name must be a Neuron class it lists or one
 * the fixture application lists: a Neuron upgrade that persists a new
 * class fails here.
 */
final class PersistedClassesTest extends TestCase
{
    private static ProviderServer $provider;

    /** @var \ArrayObject<int, string> */
    private static \ArrayObject $recorded;

    public static function setUpBeforeClass(): void
    {
        self::$provider = new ProviderServer(18711);
        self::$recorded = new \ArrayObject();
    }

    public static function tearDownAfterClass(): void
    {
        self::$provider->stop();
    }

    public function test_every_class_neuron_persists_is_listed_and_decodes(): void
    {
        $this->run_(new ToolAgent($this->harness('tool')), ['question' => 'tool please']);
        $this->run_(new ToolAgent($this->harness('answer')), ['question' => 'just answer']);
        $this->run_(new ForkingAgent($this->harness('tool')), ['question' => 'fork']);
        $this->run_(new WaitingAgent($this->harness('answer')), ['mode' => 'sleep', 'at' => time() - 1], resume: null);
        $this->run_(new WaitingAgent($this->harness('answer')), ['mode' => 'event', 'at' => time() + 60], resume: ['ok' => true]);
        $this->run_(new WaitingAgent($this->harness('answer')), ['mode' => 'event', 'at' => time() - 1], resume: null);

        foreach (['approve', 'reject', ['reject', 'not now'], 'cancel'] as $decision) {
            $this->run_(new ApprovalAgent($this->harness('tool')), ['question' => 'approve me'], approval: $decision);
        }

        $serializer = DurableHarness::serializer();
        $classes = [];
        foreach (self::$recorded as $bytes) {
            preg_match_all('/(?:^|[;{])O:\d+:"([^"]+)"/', $bytes, $match);
            foreach ($match[1] as $class) {
                $classes[$class] = true;
            }
        }

        $applications = ['Kinetis\\Neuron\\Tests\\Fixtures\\Durable\\'];
        $unlisted = array_values(array_filter(
            array_keys($classes),
            static fn (string $class): bool => !\in_array($class, AllowListSerializer::NEURON_CLASSES, true)
                && !str_starts_with($class, $applications[0]),
        ));

        sort($unlisted);
        self::assertSame([], $unlisted, 'Neuron persists classes AllowListSerializer::NEURON_CLASSES does not list');
        self::assertGreaterThan(30, \count($classes), 'the paths above exercise the persisted classes');

        foreach (self::$recorded as $bytes) {
            self::assertEquals(unserialize($bytes), $serializer->unserialize($bytes));
        }
    }

    private function harness(string $model): DurableHarness
    {
        return new DurableHarness(null, self::$provider->base, $model);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $resume a payload for the wait, null for an inputless continuation
     */
    private function run_(Agent&DurableAgent $agent, array $input, ?array $resume = [], mixed $approval = null): void
    {
        $recorder = new class (self::$recorded) implements Serializer {
            /** @param \ArrayObject<int, string> $recorded */
            public function __construct(private readonly \ArrayObject $recorded) {}

            public function serialize(mixed $value): string
            {
                $bytes = serialize($value);
                $this->recorded->append($bytes);

                return $bytes;
            }

            public function unserialize(string $data): mixed
            {
                return unserialize($data);
            }
        };

        $messages = new class ($recorder) extends InMemoryMessageStore implements MessageStoreInterface {
            public function __construct(private readonly Serializer $recorder) {}

            public function append(string $threadId, Message $message): void
            {
                $this->recorder->serialize($message);
                parent::append($threadId, $message);
            }
        };

        $agent->setPersistence(new InMemoryPersistence())
            ->setSerializer($recorder)
            ->setMessageStore($messages)
            ->setThreadId('agent:classes');

        $state = $agent->run(ExecutionRequest::start($agent->startEventFor($input), tag: $agent::class));

        if ($state->isInterrupted()) {
            $run = $agent->inspect();
            self::assertNotNull($run);

            $payload = $approval === null
                ? $resume
                : array_fill_keys(array_map(static fn ($action) => $action->id, $run->interrupt instanceof ApprovalRequest ? $run->interrupt->getActions() : []), $approval);

            $agent->run(ExecutionRequest::resume($payload, $run->runId, $run->executionAttempt));
        }

        self::assertNull($agent->inspect(), $agent::class . ' ran to completion');
    }
}
