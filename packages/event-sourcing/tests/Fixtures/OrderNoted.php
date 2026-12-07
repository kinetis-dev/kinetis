<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use EventSauce\EventSourcing\Serialization\SerializablePayload;

/**
 * Its payload shape differs from its properties, so only the constructing
 * payload serializer reproduces it.
 */
final readonly class OrderNoted implements SerializablePayload
{
    public function __construct(
        private string $text,
    ) {}

    public function text(): string
    {
        return $this->text;
    }

    #[\Override]
    public function toPayload(): array
    {
        return ['note' => strtoupper($this->text)];
    }

    #[\Override]
    public static function fromPayload(array $payload): static
    {
        return new self(strtolower((string) $payload['note']));
    }
}
