<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Attributes;

use Attribute;

/**
 * Declares a workflow: a class whose public run() method takes a
 * Kinetis\Workflow\WorkflowContext first, followed by its arguments.
 *
 * $name is what a run records to find the class again, so it outlives
 * renaming or moving the class: 1 to 128 characters of letters, digits,
 * `.`, `_`, `:` and `-`, starting with a letter, and unique in
 * the application. Every rule is checked when discovery compiles the
 * registry; see Kinetis\Workflow\WorkflowRegistry::compile().
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Workflow
{
    public function __construct(
        public string $name,
    ) {}
}
