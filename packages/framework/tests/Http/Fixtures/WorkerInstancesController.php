<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Get;
use Kinetis\Http\Routing\Router;
use Kinetis\OpenApi\OpenApiDocumentProvider;

/**
 * Records what its request's scope answers for the Kernel's Router and
 * OpenAPI document provider.
 */
final class WorkerInstancesController
{
    /** @var list<array{mixed, mixed, bool, bool, bool, bool}> */
    public static array $seen = [];

    /**
     * @return array<never, never>
     */
    #[Get('/worker-instances')]
    public function show(RequestScope $scope): array
    {
        self::$seen[] = [
            $scope->get(Router::class),
            $scope->get(OpenApiDocumentProvider::class),
            $scope->has(Router::class),
            $scope->isRegistered(Router::class),
            $scope->has(OpenApiDocumentProvider::class),
            $scope->isRegistered(OpenApiDocumentProvider::class),
        ];

        return [];
    }
}
