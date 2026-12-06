<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use DateTimeImmutable;
use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Entity;

/** An append-only record: a readonly class with an assigned identifier. */
#[Entity(table: 'audit_records')]
final readonly class AuditRecord
{
    public function __construct(
        public string $id,
        public string $action,
        #[Column(converter: EmailConverter::class)]
        public Email $actor,
        public DateTimeImmutable $recordedAt,
    ) {}
}
