<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Neuron\Tests\Fixtures\Durable\DurableHarness;
use Kinetis\Neuron\Tests\Fixtures\Durable\ForkingAgent;
use Kinetis\Neuron\Tests\Fixtures\Durable\ToolAgent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Durable runs in real queue worker processes: a parallel fork under
 * AsyncBranchRunner, and a worker killed with SIGKILL at each point where
 * it may have written history its checkpoint does not cover.
 */
final class CrashRecoveryTest extends DurableTestCase
{
    protected static function providerPort(): int
    {
        return 18712;
    }

    /**
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('dialects')]
    public function test_a_parallel_fork_with_a_tool_completes_under_async_branches(string $dialect): void
    {
        $this->boot($dialect);
        $this->runs->start(ForkingAgent::class, 'fork', ['question' => 'research']);

        self::assertCleanExit($this->worker());

        self::assertNull($this->runs->inspect('fork'), 'the run completed and released its workflow ID');
        self::assertSame(1, $this->harness()->effects());
        $conversation = $this->conversation('fork');
        self::assertCount(4, $conversation);
        self::assertMatchesRegularExpression(
            '/^UserMessage: research: left found \w+ at ([\d.]+) and right found \w+ at ([\d.]+)$/',
            $conversation[0],
        );
        preg_match_all('/at ([\d.]+)/', $conversation[0], $starts);
        self::assertLessThan(0.2, abs((float) $starts[1][0] - (float) $starts[1][1]), 'both branches were in flight at once');
        self::assertStringStartsWith('ToolCallMessage', $conversation[1]);
        self::assertStringStartsWith('ToolResultMessage', $conversation[2]);
        self::assertMatchesRegularExpression('/^AssistantMessage: answer after \d+ messages: effect #1$/', $conversation[3]);
        self::assertSame('completed', $this->indexRow('fork')['status'] ?? null);
        self::assertSame(0, $this->queued());
    }

    /**
     * @return iterable<string, array{'mysql'|'pgsql', string}>
     */
    public static function killPoints(): iterable
    {
        foreach (Backend::dialects() as $name => [$dialect]) {
            foreach (DurableHarness::KILL_POINTS as $point) {
                yield "{$name}, killed at {$point}" => [$dialect, $point];
            }
        }
    }

    /**
     * The killed worker's start job is redelivered once the queue's
     * visibility timeout passes; by then the run's lease has expired, so
     * the reserved start recovers its own run.
     *
     * @param 'mysql'|'pgsql' $dialect
     */
    #[DataProvider('killPoints')]
    public function test_a_worker_killed_mid_run_is_recovered_by_the_next_with_its_history_intact(string $dialect, string $point): void
    {
        $this->boot($dialect);
        $runId = $this->runs->start(ToolAgent::class, 'crash', ['question' => 'do it']);

        $killed = $this->worker(kill: $point);
        self::assertTrue($killed['killed'], "the worker died at {$point}: {$killed['stderr']}");
        self::assertSame($runId, $this->runs->inspect('crash')?->runId);
        $before = \count(self::$provider->requests());

        usleep((self::VISIBILITY + 1) * 1_000_000);
        self::assertCleanExit($this->worker());

        self::assertNull($this->runs->inspect('crash'), 'the recovered run completed');
        self::assertSame(1, $this->harness()->effects(), 'the tool body ran once');

        $requests = self::$provider->requests();
        self::assertCount(2, $requests, 'one question that asks for the tool and one after its result: no answer was asked for twice');
        $roles = array_column(end($requests)['messages'], 'role');
        self::assertSame(['system', 'user', 'assistant', 'tool'], $roles, 'the provider received the whole conversation');

        $conversation = $this->conversation('crash');
        $ids = array_map(static fn ($m) => $m->getId(), $this->messages->loadAll($this->runs->workflowId('crash')));
        self::assertSame($ids, array_values(array_unique($ids)), 'each message is stored once');
        self::assertCount(4, $conversation);
        self::assertSame('UserMessage: do it', $conversation[0]);
        self::assertStringStartsWith('ToolCallMessage', $conversation[1]);
        self::assertStringStartsWith('ToolResultMessage', $conversation[2]);

        $content = end($requests)['messages'][3]['content'];
        $result = \is_string($content) ? $content : (string) json_encode($content);
        if ($point === 'mid-tool') {
            self::assertStringContainsString('interrupted before its result was recorded', $result);
        } else {
            self::assertSame('effect #1', $result);
        }

        fwrite(STDERR, \sprintf(
            "[probe] %s %s: provider calls before the kill %d, after %d; appends skipped as duplicates %d\n",
            $dialect,
            $point,
            $before,
            \count($requests),
            $this->skippedAppends('crash'),
        ));
    }
}
