<?php

declare(strict_types=1);

namespace Kinetis\I18n\Tests\Fixtures;

use Kinetis\Validation\Absent;
use Kinetis\Validation\ListOf;
use Kinetis\Validation\ObjectConstraints\AtLeastOneProvided;
use Kinetis\Validation\ObjectConstraints\SameAs;

/** A DTO whose hydration raises the Hydrator's and the object rules' own violations. */
#[AtLeastOneProvided('name', 'email')]
#[SameAs('confirmation', 'email')]
final readonly class ProfileUpdate
{
    /**
     * @param list<string>|Absent $tags
     */
    public function __construct(
        public string|Absent $name = Absent::Value,
        public string|Absent $email = Absent::Value,
        public string|Absent $confirmation = Absent::Value,
        #[ListOf('string')]
        public array|Absent $tags = Absent::Value,
    ) {}
}
