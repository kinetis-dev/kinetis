<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests\Fixtures;

use Kinetis\Http\CurrentUserInterface;
use Kinetis\Session\SessionUserProviderInterface;

final class InMemorySessionUsers implements SessionUserProviderInterface
{
    /** @var list<string|int> */
    public array $lookups = [];

    /** @param list<string|int> $known */
    public function __construct(private readonly array $known) {}

    #[\Override]
    public function findById(string|int $id): ?CurrentUserInterface
    {
        $this->lookups[] = $id;

        if (!\in_array($id, $this->known, true)) {
            return null;
        }

        return new readonly class ($id) implements CurrentUserInterface {
            public function __construct(private string|int $id) {}

            #[\Override]
            public function id(): string|int
            {
                return $this->id;
            }
        };
    }
}
