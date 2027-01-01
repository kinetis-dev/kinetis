<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Durable;

use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Workflow\Persistence\Serializer;

/**
 * PHP serialization whose decoding instantiates only the classes Neuron
 * persists and the ones the application lists. Application-scoped and
 * immutable.
 *
 * unserialize() turns a class outside `allowed_classes` into
 * `__PHP_Incomplete_Class` rather than refusing it, and Neuron returns
 * memoized values unchecked, so the decoded value is walked and any
 * incomplete object refuses the whole record. No constructor, magic
 * method or destructor of an unlisted class runs. Enum cases decode
 * whatever the list says; they carry no code.
 *
 * The application lists the classes its own values carry: its start
 * events, the objects it puts in agent state, and what its tools return.
 */
final readonly class AllowListSerializer implements Serializer
{
    /**
     * The classes Neuron writes into workflow records and chat messages.
     * A test runs the agent paths and fails when Neuron persists a class
     * this list does not name. The value classes those records hold on
     * other paths (content blocks, citations, deferred tool results) are
     * listed with them.
     */
    public const array NEURON_CLASSES = [
        \DateTimeImmutable::class,
        \NeuronAI\Agent\AgentRunOptions::class,
        \NeuronAI\Agent\AgentState::class,
        \NeuronAI\Agent\Events\AIInferenceEvent::class,
        \NeuronAI\Agent\Events\AgentOutputEvent::class,
        \NeuronAI\Agent\Events\AgentStartEvent::class,
        \NeuronAI\Agent\Events\AwaitToolResultsEvent::class,
        \NeuronAI\Agent\Events\StructuredInferenceEvent::class,
        \NeuronAI\Agent\Events\ToolCallEvent::class,
        \NeuronAI\Agent\InferenceRequest::class,
        \NeuronAI\Agent\Interrupt\Action::class,
        \NeuronAI\Agent\Interrupt\ApprovalRequest::class,
        \NeuronAI\Agent\Interrupt\ToolResultsRequest::class,
        \NeuronAI\Chat\Messages\AssistantMessage::class,
        \NeuronAI\Chat\Messages\Citation::class,
        \NeuronAI\Chat\Messages\ContentBlocks\AudioContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\FileContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\ImageContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\SystemContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\TextContent::class,
        \NeuronAI\Chat\Messages\ContentBlocks\VideoContent::class,
        \NeuronAI\Chat\Messages\Message::class,
        \NeuronAI\Chat\Messages\SystemMessage::class,
        \NeuronAI\Chat\Messages\ToolCallMessage::class,
        \NeuronAI\Chat\Messages\ToolResultMessage::class,
        \NeuronAI\Chat\Messages\Usage::class,
        \NeuronAI\Chat\Messages\UserMessage::class,
        \NeuronAI\Providers\ProviderResponse::class,
        \NeuronAI\Tools\ToolCall::class,
        \NeuronAI\Tools\ToolOutput::class,
        \NeuronAI\Workflow\Events\BranchPausedEvent::class,
        \NeuronAI\Workflow\Events\InterruptEvent::class,
        \NeuronAI\Workflow\Events\ParallelEvent::class,
        \NeuronAI\Workflow\Events\StartEvent::class,
        \NeuronAI\Workflow\Events\StopEvent::class,
        \NeuronAI\Workflow\Executor\ActiveInterrupt::class,
        \NeuronAI\Workflow\Executor\Ignition::class,
        \NeuronAI\Workflow\Executor\StepResult::class,
        \NeuronAI\Workflow\Executor\WorkflowControl::class,
        \NeuronAI\Workflow\Interrupt\ResumeInput::class,
        \NeuronAI\Workflow\Interrupt\SleepUntilRequest::class,
        \NeuronAI\Workflow\Interrupt\WaitForEventRequest::class,
        \NeuronAI\Workflow\WorkflowState::class,
    ];

    /** How deep decoding descends; an array that refers to itself never ends. */
    private const int MAX_DEPTH = 512;

    /** @var list<string> */
    private array $allowed;

    /**
     * @param list<class-string> $classes the application's classes, added to Neuron's
     */
    public function __construct(array $classes = [])
    {
        $this->allowed = array_values(array_unique([...self::NEURON_CLASSES, ...$classes]));
    }

    #[\Override]
    public function serialize(mixed $value): string
    {
        return serialize($value);
    }

    #[\Override]
    public function unserialize(string $data): mixed
    {
        $value = @unserialize($data, ['allowed_classes' => $this->allowed]);

        if ($value === false && $data !== serialize(false)) {
            throw new PersistenceException('Unable to unserialize a persisted Neuron record.');
        }

        $seen = [];
        $this->assertComplete($value, 0, $seen);

        return $value;
    }

    /**
     * @param array<int, true> $seen object IDs already walked
     */
    private function assertComplete(mixed $value, int $depth, array &$seen): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new PersistenceException('A persisted Neuron record nests deeper than ' . self::MAX_DEPTH . ' levels.');
        }

        if (\is_array($value)) {
            foreach ($value as $item) {
                $this->assertComplete($item, $depth + 1, $seen);
            }

            return;
        }

        if (!\is_object($value) || isset($seen[spl_object_id($value)])) {
            return;
        }

        if ($value instanceof \__PHP_Incomplete_Class) {
            $name = get_mangled_object_vars($value)['__PHP_Incomplete_Class_Name'] ?? null;
            $name = \is_string($name) ? $name : 'an unnamed class';

            throw new PersistenceException(
                "A persisted Neuron record names {$name}, which the AllowListSerializer does not list.",
            );
        }

        $seen[spl_object_id($value)] = true;

        foreach (get_mangled_object_vars($value) as $property) {
            $this->assertComplete($property, $depth + 1, $seen);
        }
    }
}
