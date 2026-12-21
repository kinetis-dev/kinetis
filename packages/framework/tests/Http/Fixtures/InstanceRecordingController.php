<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Get;

/**
 * A controller without a constructor that records, for each call, itself
 * and what its request's scope answers for its class.
 */
final class InstanceRecordingController
{
    /** @var list<array{self, mixed}> */
    public static array $calls = [];

    /**
     * @return array<never, never>
     */
    #[Get('/recorded-instance')]
    public function show(RequestScope $scope): array
    {
        self::$calls[] = [$this, $scope->get(self::class)];

        return [];
    }
}
