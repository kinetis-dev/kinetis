<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

/**
 * Where a task stands, as the `io.modelcontextprotocol/tasks` extension
 * names it. `InputRequired` waits for the client's `tasks/update`;
 * `Completed`, `Failed` and `Cancelled` are terminal. A tool that ran and
 * refused is `Completed` with an error result: `Failed` is reserved for a
 * JSON-RPC error.
 */
enum TaskStatus: string
{
    case Working = 'working';
    case InputRequired = 'input_required';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
