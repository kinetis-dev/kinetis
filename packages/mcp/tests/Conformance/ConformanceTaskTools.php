<?php

declare(strict_types=1);

namespace Kinetis\McpConformance;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\TaskSupport;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\ToolResult;
use RuntimeException;

/**
 * The reference tools the suite's `io.modelcontextprotocol/tasks`
 * scenarios call by name. A task tool runs on a queue worker through
 * kinetis/mcp-tasks when the client declares the extension. Otherwise
 * an optional one runs inline and a required one, `failing_job` and
 * `test_tool_with_task` as the suite registers them, is refused with
 * -32021; `greet` always runs inline.
 *
 * `slow_compute` sleeps on its worker the way CPU-bound work would hold
 * it, a second at a time, and reports after each, which is where a task
 * sees `tasks/cancel`. `multi_input` asks its two questions one after the
 * other, since a tool asks one question at a time.
 */
final readonly class ConformanceTaskTools
{
    #[McpTool(name: 'greet', description: 'Greets by name')]
    public function greet(string $name): ToolResult
    {
        return ToolResult::text("Hello, {$name}!");
    }

    #[McpTool(name: 'slow_compute', description: 'Sleeps for the given seconds, then answers', task: TaskSupport::Optional)]
    public function slowCompute(ProgressReporter $progress, int $seconds, string $label = ''): ToolResult
    {
        for ($elapsed = 1; $elapsed <= $seconds; $elapsed++) {
            sleep(1);
            $progress->report($elapsed, $seconds);
        }

        return ToolResult::text("Computed {$label} after {$seconds}s.");
    }

    #[McpTool(name: 'failing_job', description: 'Reports a tool error after a second', task: TaskSupport::Required)]
    public function failingJob(): ToolResult
    {
        sleep(1);

        return ToolResult::error('The job failed.');
    }

    #[McpTool(name: 'protocol_error_job', description: 'Throws', task: TaskSupport::Optional)]
    public function protocolErrorJob(): ToolResult
    {
        throw new RuntimeException('The job crashed.');
    }

    #[McpTool(name: 'confirm_delete', description: 'Deletes a file once the user confirms', task: TaskSupport::Optional)]
    public function confirmDelete(string $filename, Elicitation $elicitation): ToolResult
    {
        $answer = $elicitation->elicit('confirm', "Delete {$filename}?", ConformanceTools::schema('confirm', 'boolean'));

        return ToolResult::text($answer->accepted() ? "Deleted {$filename}." : "Kept {$filename}.");
    }

    #[McpTool(name: 'multi_input', description: 'Asks for a name, then a colour', task: TaskSupport::Optional)]
    public function multiInput(Elicitation $elicitation): ToolResult
    {
        $name = $elicitation->elicit('name', 'What is your name?', ConformanceTools::schema('name', 'string'));
        $color = $elicitation->elicit('color', 'What is your favorite color?', ConformanceTools::schema('color', 'string'));

        return ToolResult::text(
            ConformanceTools::text($name->content['name'] ?? null) . ' likes ' . ConformanceTools::text($color->content['color'] ?? null) . '.',
        );
    }

    #[McpTool(name: 'test_tool_with_task', description: 'Asks for a name, then answers as a task', task: TaskSupport::Required)]
    public function withTask(Elicitation $elicitation): ToolResult
    {
        $answer = $elicitation->elicit('user_name', 'What is your name?', ConformanceTools::schema('name', 'string'));

        return ToolResult::text('Hello, ' . ConformanceTools::text($answer->content['name'] ?? null) . '!');
    }
}
