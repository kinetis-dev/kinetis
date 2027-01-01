<?php

declare(strict_types=1);

/**
 * Proves Psalm's taint analysis sees Kinetis's own sinks. Each file in
 * psalm-taint/planted/ passes a request value, from `$_GET` or a PSR-7
 * request, into one annotated Kinetis method; this runs
 * `psalm --taint-analysis` over them, with the persistence and
 * query-builder sources and HtmlResponse loaded, and requires exactly the
 * issue PSALM_TAINT_EXPECTED names for each file, reported at that sink.
 * A file mapped to null must report nothing. A removed
 * `@psalm-taint-sink` annotation therefore fails here.
 *
 * Usage: php tools/check-psalm-taint.php
 */

const PSALM_TAINT_FIXTURE = __DIR__ . '/psalm-taint';

/**
 * Fixture file => [issue type, sink the trace ends at], or null for a
 * file that must report nothing.
 */
const PSALM_TAINT_EXPECTED = [
    'planted/sql-link-query.php' => ['TaintedSql', 'Kinetis\Persistence\Contract\SqlLink::query'],
    'planted/sql-link-execute.php' => ['TaintedSql', 'Kinetis\Persistence\Contract\MysqlLink::execute'],
    'planted/query-select-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Query::selectRaw'],
    'planted/query-where-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Query::whereRaw'],
    'planted/query-group-by-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Query::groupByRaw'],
    'planted/query-having-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Query::havingRaw'],
    'planted/query-order-by-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Query::orderByRaw'],
    'planted/conditions-where-raw.php' => ['TaintedSql', 'Kinetis\QueryBuilder\Conditions::whereRaw'],
    'planted/request-query-params.php' => ['TaintedSql', 'Kinetis\Persistence\Contract\SqlLink::query'],
    'planted/html-response-create.php' => ['TaintedHtml', 'Kinetis\Http\Responses\HtmlResponse::create'],
    'planted/safe.php' => null,
];

/**
 * @param array<string, array{string, string}|null> $expected
 * @param list<string> $fixtureFiles every planted file, relative to the fixture
 * @param list<mixed> $issues Psalm's JSON report
 * @return list<string> problems, empty when every expectation holds
 */
function psalmTaintProblems(array $expected, array $fixtureFiles, array $issues): array
{
    $problems = [];

    foreach (array_diff($fixtureFiles, array_keys($expected)) as $file) {
        $problems[] = "{$file} has no expectation in PSALM_TAINT_EXPECTED.";
    }

    foreach (array_diff(array_keys($expected), $fixtureFiles) as $file) {
        $problems[] = "{$file} is expected but does not exist.";
    }

    $reported = [];

    foreach ($issues as $issue) {
        if (!is_array($issue) || !is_string($issue['file_name'] ?? null) || !is_string($issue['type'] ?? null)) {
            $problems[] = 'Psalm reported an issue without a file name and type.';

            continue;
        }

        $trace = is_array($issue['taint_trace'] ?? null) ? $issue['taint_trace'] : [];
        $last = end($trace);
        $label = is_array($last) && is_string($last['label'] ?? null) ? $last['label'] : '';
        $reported[$issue['file_name']][] = [$issue['type'], $label];
    }

    foreach ($expected as $file => $expectation) {
        $found = $reported[$file] ?? [];
        unset($reported[$file]);

        if ($expectation === null) {
            foreach ($found as [$type, $label]) {
                $problems[] = "{$file}: expected no issue, Psalm reported {$type} ({$label}).";
            }

            continue;
        }

        [$type, $sink] = $expectation;

        if ($found !== [[$type, "call to {$sink}"]]) {
            $described = $found === [] ? 'nothing' : implode(', ', array_map(
                static fn (array $entry): string => "{$entry[0]} ({$entry[1]})",
                $found,
            ));
            $problems[] = "{$file}: expected one {$type} at {$sink}, Psalm reported {$described}.";
        }
    }

    foreach ($reported as $file => $found) {
        foreach ($found as [$type, $label]) {
            $problems[] = "{$file}: unexpected {$type} ({$label}).";
        }
    }

    return $problems;
}

function psalmTaintMain(): int
{
    $process = proc_open(
        [
            PHP_BINARY,
            __DIR__ . '/vendor/bin/psalm',
            '--config=' . PSALM_TAINT_FIXTURE . '/psalm.xml',
            '--taint-analysis',
            '--no-progress',
            '--no-cache',
            '--output-format=json',
        ],
        [1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
        __DIR__,
    );

    if ($process === false) {
        fwrite(STDERR, "Could not start Psalm.\n");

        return 1;
    }

    // @phpstan-ignore offsetAccess.notFound (proc_open() opens a pipe for each descriptor it was given, or fails)
    $stdout = $pipes[1];
    $output = stream_get_contents($stdout);
    fclose($stdout);
    $status = proc_close($process);

    // Psalm exits 2 when it reports issues, which the planted files must.
    if (($status !== 0 && $status !== 2) || $output === false) {
        fwrite(STDERR, "Psalm failed with exit status {$status}.\n");

        return 1;
    }

    try {
        $issues = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "Psalm's report is not valid JSON: {$e->getMessage()}\n");

        return 1;
    }

    $planted = glob(PSALM_TAINT_FIXTURE . '/planted/*.php');
    $fixtureFiles = array_map(
        static fn (string $path): string => 'planted/' . basename($path),
        $planted === false ? [] : $planted,
    );

    $problems = psalmTaintProblems(PSALM_TAINT_EXPECTED, $fixtureFiles, is_array($issues) ? array_values($issues) : [$issues]);

    foreach ($problems as $problem) {
        fwrite(STDERR, "{$problem}\n");
    }

    if ($problems !== []) {
        return 1;
    }

    echo "Psalm reports every planted Kinetis taint sink.\n";

    return 0;
}

// See generate-composer.php for the entry-point guard.
if (PHP_SAPI === 'cli' && current(get_included_files()) === __FILE__) {
    exit(psalmTaintMain());
}
