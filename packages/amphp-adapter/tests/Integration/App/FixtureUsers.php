<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests\Integration\App;

use Kinetis\Auth\UserProviderInterface;
use Kinetis\Http\CurrentUserInterface;

final class FixtureUsers implements UserProviderInterface
{
    private const array TOKENS = ['alice-token' => 'alice', 'bob-token' => 'bob', 'carol-token' => 'carol'];

    #[\Override]
    public function findByToken(string $token): ?CurrentUserInterface
    {
        $id = self::TOKENS[$token] ?? null;

        return $id === null ? null : new FixtureUser($id);
    }
}
