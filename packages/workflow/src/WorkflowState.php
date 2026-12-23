<?php

declare(strict_types=1);

namespace Kinetis\Workflow;

/**
 * Running covers a run that is executing, waiting or due; Completed and
 * Failed are settled, and a settled run never runs again.
 */
enum WorkflowState: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
