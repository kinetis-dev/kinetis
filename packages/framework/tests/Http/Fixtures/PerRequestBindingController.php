<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Http\Attributes\Body;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Patch;
use Kinetis\Http\Attributes\Query;
use Kinetis\Http\CurrentUserInterface;

/**
 * Echoes everything one request bound: a path parameter, a query value,
 * a body DTO, and a request-scoped service through the constructor and
 * through a method parameter; a second method on the same controller
 * binds the same placeholder differently.
 */
#[Middleware(HeaderUserMiddleware::class)]
final readonly class PerRequestBindingController
{
    public function __construct(
        private CurrentUserInterface $constructedUser,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[Patch('/per-request/{id}')]
    public function update(int $id, #[Query] string $tag, #[Body] CreateNoteRequest $note, CurrentUserInterface $user): array
    {
        return [
            'id' => $id,
            'tag' => $tag,
            'title' => $note->title,
            'subtitle' => $note->subtitle,
            'constructedUser' => $this->constructedUser->id(),
            'user' => $user->id(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[Get('/per-request/{id}/other')]
    public function other(string $id, #[Query] ?string $tag = null): array
    {
        return ['method' => 'other', 'id' => $id, 'tag' => $tag, 'user' => $this->constructedUser->id()];
    }
}
