<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Queue\QueueInterface;
use Kinetis\Workflow\PackageBootstrap;
use Kinetis\Workflow\Tests\Fixtures\RecordingQueue;
use Kinetis\Workflow\WorkflowEngine;
use Kinetis\Workflow\WorkflowRegistry;
use Kinetis\Workflow\Workflows;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PackageBootstrapTest extends TestCase
{
    public function test_the_services_are_bound_and_built_only_when_resolved(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['WORKFLOW_DB_CONNECTION_NAME' => 'workflows']));
        $app->bind('db.workflows', fn (): PostgresLink => $this->createStub(PostgresLink::class));
        $app->instance(QueueInterface::class, new RecordingQueue());
        $app->instance(WorkflowRegistry::class, WorkflowRegistry::fromArray(['workflows' => []]));
        $app->boot();

        $workflows = $app->get(Workflows::class);

        self::assertSame($workflows, $app->createRequestScope()->get(Workflows::class));
        self::assertInstanceOf(WorkflowEngine::class, $app->get(WorkflowEngine::class));
    }

    public function test_a_missing_connection_names_the_setting(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->instance(QueueInterface::class, new RecordingQueue());
        $app->instance(WorkflowRegistry::class, WorkflowRegistry::fromArray(['workflows' => []]));
        $app->boot();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"db.default" is not bound');

        $app->get(Workflows::class);
    }

    public function test_a_missing_queue_names_the_setting(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->bind('db.default', fn (): PostgresLink => $this->createStub(PostgresLink::class));
        $app->instance(WorkflowRegistry::class, WorkflowRegistry::fromArray(['workflows' => []]));
        $app->boot();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('QUEUE_CONNECTION');

        $app->get(WorkflowEngine::class);
    }

    public function test_a_lease_under_one_second_is_refused(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config(['WORKFLOW_LEASE_SECONDS' => '0']));
        $app->bind('db.default', fn (): PostgresLink => $this->createStub(PostgresLink::class));
        $app->instance(QueueInterface::class, new RecordingQueue());
        $app->instance(WorkflowRegistry::class, WorkflowRegistry::fromArray(['workflows' => []]));
        $app->boot();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one second');

        $app->get(WorkflowEngine::class);
    }
}
