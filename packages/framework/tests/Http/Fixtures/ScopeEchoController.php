<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Get;

/**
 * Reports the ScopedValue its constructor and its method each received,
 * after a Pause the request's scope supplies, so a test can suspend one
 * request between the two resolutions and dispatch another meanwhile.
 */
final readonly class ScopeEchoController
{
    public function __construct(private ScopedValue $own) {}

    /**
     * @return array<string, string>
     */
    #[Get('/echo')]
    public function echo(Pause $pause, ScopedValue $value): array
    {
        return ['argument' => $value->label, 'controller' => $this->own->label];
    }
}
