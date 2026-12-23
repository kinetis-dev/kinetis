<?php

declare(strict_types=1);

namespace Kinetis\Workflow\Tests\Console;

use InvalidArgumentException;
use Kinetis\Console\CommandArguments;
use Kinetis\Console\Output;
use Kinetis\Workflow\Console\PruneCommand;
use Kinetis\Workflow\WorkflowEngine;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PruneCommandTest extends TestCase
{
    public function test_prune_requires_an_age_with_a_unit(): void
    {
        $engine = new ReflectionClass(WorkflowEngine::class)->newInstanceWithoutConstructor();
        $command = new PruneCommand($engine, Output::forStreams(STDOUT, STDERR));

        foreach ([[], ['--older-than'], ['--older-than=30'], ['--older-than=0d'], ['--older-than=5w'], ['--older-than=-1d']] as $argv) {
            try {
                $command->run(CommandArguments::parse($argv));
                self::fail('prune ran with ' . json_encode($argv));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('--older-than', $e->getMessage());
            }
        }
    }
}
