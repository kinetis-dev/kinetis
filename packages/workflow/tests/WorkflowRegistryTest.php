<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Cache\Exception\CacheArtifactExceptionInterface;
use Kinetis\Workflow\Exception\InvalidWorkflowException;
use Kinetis\Workflow\Tests\Fixtures\DuplicateProject\Second;
use Kinetis\Workflow\Tests\Fixtures\NoContextProject\NoContext;
use Kinetis\Workflow\Tests\Fixtures\Project\ContendedWorkflow;
use Kinetis\Workflow\Tests\Fixtures\Project\CrashingWorkflow;
use Kinetis\Workflow\WorkflowRegistry;
use PHPUnit\Framework\TestCase;

final class WorkflowRegistryTest extends TestCase
{
    public function test_compile_finds_every_workflow_and_round_trips_through_exported_data(): void
    {
        $data = WorkflowRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/Project'));

        $file = tempnam(sys_get_temp_dir(), 'workflows');
        self::assertIsString($file);
        file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
        $exported = require $file;
        unlink($file);
        self::assertIsArray($exported);
        $registry = WorkflowRegistry::fromArray($exported);

        self::assertSame(
            ['test.check-first', 'test.contended', 'test.crashing', 'test.keyed', 'test.long-work', 'test.refused-transaction', 'test.retrying', 'test.shipment', 'test.signal', 'test.sleeping'],
            array_keys($data['workflows']),
        );
        self::assertSame(CrashingWorkflow::class, $registry->classFor('test.crashing'));
        self::assertSame('test.contended', $registry->nameOf(ContendedWorkflow::class));
        self::assertNull($registry->classFor('test.unknown'));
        self::assertNull($registry->nameOf(self::class));
    }

    public function test_compile_rejects_a_name_declared_twice(): void
    {
        $this->expectException(InvalidWorkflowException::class);
        $this->expectExceptionMessage('#[Workflow] on ' . Second::class . ': the name "test.twice" is already declared by');

        WorkflowRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/DuplicateProject'));
    }

    public function test_compile_rejects_a_run_method_without_the_context(): void
    {
        $this->expectException(InvalidWorkflowException::class);
        $this->expectExceptionMessage('#[Workflow] on ' . NoContext::class . ': run() must be a public instance method');

        WorkflowRegistry::compile(new DiscoveryContext(__DIR__ . '/Fixtures/NoContextProject'));
    }

    public function test_from_array_refuses_a_malformed_name(): void
    {
        $this->expectException(CacheArtifactExceptionInterface::class);

        WorkflowRegistry::fromArray(['workflows' => ['not a name' => self::class]]);
    }
}
