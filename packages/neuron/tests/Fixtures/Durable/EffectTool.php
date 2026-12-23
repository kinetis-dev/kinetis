<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Fixtures\Durable;

use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;

/**
 * A tool with a real side effect: a row in `durable_effects`.
 */
final class EffectTool extends Tool
{
    protected string $name = 'effect';

    protected ?string $description = 'Record an effect.';

    public function __construct(private readonly DurableHarness $harness) {}

    protected function properties(): array
    {
        return [new ToolProperty('note', PropertyType::STRING, 'What to record.', true)];
    }

    public function __invoke(string $note): string
    {
        return 'effect #' . $this->harness->recordEffect($note);
    }
}
