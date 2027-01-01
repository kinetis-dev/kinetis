<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Head;
use Kinetis\Http\Attributes\Post;

/**
 * GET routes with and without an explicit HEAD route on the same
 * template, static and parameterized, and a path no GET route answers.
 */
final readonly class HeadRoutingController
{
    #[Get('/docs')]
    public function docs(): array
    {
        return [];
    }

    #[Head('/docs')]
    public function docsHead(): array
    {
        return [];
    }

    #[Get('/files/{name}')]
    public function file(string $name): array
    {
        return [];
    }

    #[Head('/files/{name}')]
    public function fileHead(string $name): array
    {
        return [];
    }

    #[Get('/items/{id}')]
    public function item(string $id): array
    {
        return [];
    }

    #[Post('/items/new')]
    public function newItem(): array
    {
        return [];
    }

    #[Post('/submit')]
    public function submit(): array
    {
        return [];
    }
}
