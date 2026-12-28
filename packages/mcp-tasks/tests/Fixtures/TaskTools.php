<?php

declare(strict_types=1);

namespace Kinetis\McpTasks\Tests\Fixtures;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\TaskSupport;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ToolResult;
use RuntimeException;

/**
 * Task tools covering each way a task ends, one that asks the user, one
 * that asks two questions at once, and one that reports progress.
 * TaskToolRuns counts what ran.
 */
final readonly class TaskTools
{
    #[McpTool(name: 'build_report', description: 'Builds a report', task: TaskSupport::Optional)]
    public function report(int $rows): array
    {
        TaskToolRuns::$runs[] = 'build_report';

        return ['rows' => $rows];
    }

    #[McpTool(name: 'refuse', description: 'Runs and refuses', task: TaskSupport::Optional)]
    public function refuse(): ToolResult
    {
        return ToolResult::error('Refused.');
    }

    #[McpTool(name: 'explode', description: 'Throws', task: TaskSupport::Optional)]
    public function explode(): array
    {
        throw new RuntimeException('A secret path: /etc/passwd');
    }

    #[McpTool(name: 'long_job', description: 'Works in three steps, reporting each', task: TaskSupport::Optional)]
    public function longJob(ProgressReporter $progress): array
    {
        foreach ([1, 2, 3] as $step) {
            TaskToolRuns::$runs[] = "long_job step {$step}";
            (TaskToolRuns::$onStep)?->__invoke($step);
            $progress->report($step, 3);
        }

        return ['steps' => 3];
    }

    #[McpTool(name: 'plan_trip', description: 'Asks for the dates and a seat at once', task: TaskSupport::Optional)]
    public function planTrip(Elicitation $elicitation): array
    {
        TaskToolRuns::$runs[] = 'plan_trip';
        $answers = $elicitation->elicitAll([
            'dates' => new ElicitationRequest('Which dates?', ['type' => 'object', 'properties' => ['dates' => ['type' => 'string']]]),
            'seat' => new ElicitationRequest('Which seat?', ['type' => 'object', 'properties' => ['seat' => ['type' => 'string']]]),
        ]);

        return ['dates' => $answers['dates']->content['dates'] ?? null, 'seat' => $answers['seat']->content['seat'] ?? null];
    }

    #[McpTool(name: 'approve_refund', description: 'Refunds once the user approves', task: TaskSupport::Optional)]
    public function approve(int $orderId, Elicitation $elicitation): array
    {
        TaskToolRuns::$runs[] = 'approve_refund before asking';
        $answer = $elicitation->elicit('confirm', "Refund order {$orderId}?", [
            'type' => 'object',
            'properties' => ['reason' => ['type' => 'string', 'maxLength' => 10]],
        ]);
        TaskToolRuns::$runs[] = 'approve_refund after the answer';

        return $answer->accepted()
            ? ['refunded' => $orderId, 'reason' => $answer->content['reason'] ?? null]
            : ['refunded' => null, 'action' => $answer->action->value];
    }
}
