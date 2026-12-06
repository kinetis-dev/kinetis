<?php

declare(strict_types=1);

namespace Kinetis\Orm\Tests\Fixtures;

use Kinetis\Orm\Attributes\Column;
use Kinetis\Orm\Attributes\Embeddable;

/** A mutable embeddable with a converted column and a renamed, nullable one. */
#[Embeddable]
final class Contact
{
    public function __construct(
        #[Column(converter: EmailConverter::class)]
        public Email $email,
        #[Column(name: 'telephone')]
        public ?string $phone = null,
    ) {}
}
