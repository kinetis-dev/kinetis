<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests;

use InvalidArgumentException;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Queue\Exception\UnserializableJobException;
use Kinetis\Workflow\Internal\WorkflowStore;
use Kinetis\Workflow\Tests\Fixtures\Project\KeyedWorkflow;
use Kinetis\Workflow\Tests\Fixtures\RecordingQueue;
use Kinetis\Workflow\WorkflowRegistry;
use Kinetis\Workflow\Workflows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

/**
 * What start() and signal() refuse before any statement runs.
 */
final class WorkflowsTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, array<string, mixed>, ?string, class-string<\Throwable>, string}>
     */
    public static function refusedStarts(): iterable
    {
        $placedAt = new \DateTimeImmutable();

        yield 'an unregistered class' => [stdClass::class, [], null, InvalidArgumentException::class, 'is not a registered #[Workflow] class'];
        yield 'a malformed id' => [KeyedWorkflow::class, [], 'a b', InvalidArgumentException::class, 'run id'];
        yield 'a missing argument' => [KeyedWorkflow::class, ['placedAt' => $placedAt], null, InvalidArgumentException::class, 'requires "$priority"'];
        yield 'an unknown argument' => [KeyedWorkflow::class, ['priority' => 'high', 'placedAt' => $placedAt, 'extra' => 1], null, InvalidArgumentException::class, '"extra" names no parameter'];
        yield 'a value no type restores' => [KeyedWorkflow::class, ['priority' => new stdClass(), 'placedAt' => $placedAt], null, UnserializableJobException::class, '"priority"'];
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $args
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('refusedStarts')]
    public function test_start_refuses_before_writing(string $class, array $args, ?string $id, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $this->workflows()->start($class, $args, $id);
    }

    public function test_signal_refuses_a_payload_that_is_not_json(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The payload of signal "approve" must be a JSON value');

        $this->workflows()->signal('run', 'approve', ['at' => new stdClass()]);
    }

    private function workflows(): Workflows
    {
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::never())->method('execute');
        $link->expects(self::never())->method('beginTransaction');

        return new Workflows(
            new WorkflowStore($link, new RecordingQueue(), new NullLogger()),
            WorkflowRegistry::fromArray(['workflows' => ['test.keyed' => KeyedWorkflow::class]]),
        );
    }
}
