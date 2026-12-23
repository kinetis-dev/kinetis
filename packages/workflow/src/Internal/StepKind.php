<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Internal;

/**
 * What a context call recorded, stored with its name so a replay can
 * tell the same call from a changed one.
 *
 * @internal
 */
enum StepKind: string
{
    case Step = 'step';
    case Transaction = 'transaction';
    case Sleep = 'sleep';
    case Signal = 'signal';
    case Now = 'now';

    public function describe(string $name): string
    {
        return $name === '' ? "{$this->value}()" : "{$this->value}(\"{$name}\")";
    }
}
