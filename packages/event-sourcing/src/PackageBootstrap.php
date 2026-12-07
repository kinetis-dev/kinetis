<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing;

use EventSauce\Clock\SystemClock;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\DotSeparatedSnakeCaseInflector;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializerSupportingObjectMapperAndSerializablePayload;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Container\RequestScope;

/**
 * Declared via extra.kinetis and run ahead of the application's own
 * bootstrap.php, so an application rebinding any of these ids replaces
 * the default.
 *
 * The serializer, the class name inflector and the header decorator are
 * request-neutral and bound once per worker. The payload serializer is
 * constructed explicitly: left to itself, ConstructingMessageSerializer
 * resolves a process-wide static chosen from an environment variable.
 *
 * AggregateRepositories is bound on every request scope: it holds the
 * request's TransactionGuard and TransactionalEventDispatcher, so it never
 * reaches the application scope.
 */
final class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $app->bind(ClassNameInflector::class, static fn (): ClassNameInflector => new DotSeparatedSnakeCaseInflector());

        $app->bind(MessageSerializer::class, static function (AppScope $app): MessageSerializer {
            /** @var ClassNameInflector $inflector */
            $inflector = $app->get(ClassNameInflector::class);

            return new ConstructingMessageSerializer($inflector, new PayloadSerializerSupportingObjectMapperAndSerializablePayload());
        });

        $app->bind(MessageDecorator::class, static function (AppScope $app): MessageDecorator {
            /** @var ClassNameInflector $inflector */
            $inflector = $app->get(ClassNameInflector::class);

            return new DefaultHeadersDecorator($inflector, new SystemClock());
        });

        $app->onRequestScopeCreated(static function (RequestScope $scope): void {
            $scope->bind(AggregateRepositories::class);
        });
    }
}
