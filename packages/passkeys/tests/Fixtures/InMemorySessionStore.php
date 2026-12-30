<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Fixtures;

use Kinetis\Session\SessionStoreInterface;

final class InMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    #[\Override]
    public function read(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }

    #[\Override]
    public function create(string $id, array $data, int $lifetimeSeconds): void
    {
        $this->sessions[$id] = \json_decode(\json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function update(string $id, array $data, int $lifetimeSeconds): bool
    {
        if (!isset($this->sessions[$id])) {
            return false;
        }

        $this->create($id, $data, $lifetimeSeconds);

        return true;
    }

    #[\Override]
    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }
}
