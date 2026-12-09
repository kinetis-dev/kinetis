<?php

declare(strict_types=1);

// A supervisor over children that behave as SUPERVISE_CHILD names, with
// no application: SupervisorTest observes the parent's restarts, logs
// and exit status.
//
// - fail: exits with 1 at once, never ready;
// - slow-fail: exits with 1 after 5.5 s, never ready;
// - serve: reports ready, then exits with 0 on SIGTERM;
// - ignore-term: reports ready, then ignores SIGTERM.
//
// A child that reports ready writes "ready <pid>" to standard error.

require __DIR__ . '/../../vendor/autoload.php';

use Kinetis\AmphpAdapter\ServerConfig;
use Kinetis\AmphpAdapter\Supervisor;

$behaviour = (string) getenv('SUPERVISE_CHILD');
$listener = Supervisor::listen(new ServerConfig(host: '127.0.0.1', port: 0));

exit((new Supervisor(1, (float) getenv('SUPERVISE_SHUTDOWN_TIMEOUT'), static function ($socket, Closure $ready) use ($behaviour): int {
    if ($behaviour === 'fail') {
        return 1;
    }

    if ($behaviour === 'slow-fail') {
        usleep(5_500_000);

        return 1;
    }

    $stopping = false;
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, $behaviour === 'ignore-term' ? SIG_IGN : static function () use (&$stopping): void {
        $stopping = true;
    });

    $ready();
    fwrite(STDERR, 'ready ' . getmypid() . "\n");

    while (!$stopping) {
        usleep(20_000);
    }

    return 0;
}))->run($listener));
