<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Put;

/**
 * One method behind two routes: `$id` is a path parameter on the GET
 * route and its own default on the PUT route.
 */
final readonly class SharedMethodController
{
    /**
     * @return array{id: string}
     */
    #[Get('/shared/{id}')]
    #[Put('/shared')]
    public function show(string $id = 'none'): array
    {
        return ['id' => $id];
    }
}
