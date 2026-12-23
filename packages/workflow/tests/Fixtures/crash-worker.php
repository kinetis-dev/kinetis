<?php

declare(strict_types=1);

// One queue worker delivery of the crashing workflow, in a process of
// its own, ended by Effects::crashAt() where WORKFLOW_CRASH_AT names.

use Kinetis\Workflow\Tests\Fixtures\Effects;
use Kinetis\Workflow\Tests\Fixtures\Project\CrashingWorkflow;
use Kinetis\Workflow\Tests\Integration\Backend;
use Kinetis\Workflow\Tests\Integration\Harness;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var 'mysql'|'pgsql' $dialect */
$dialect = (string) getenv('WORKFLOW_DIALECT');
$harness = new Harness(
    Backend::link($dialect),
    ['test.crashing' => CrashingWorkflow::class],
    lease: (int) getenv('WORKFLOW_LEASE'),
    effects: new Effects(Backend::link($dialect)),
);
$harness->work(1);
