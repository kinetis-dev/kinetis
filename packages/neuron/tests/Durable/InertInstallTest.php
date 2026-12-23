<?php

declare(strict_types=1);

namespace Kinetis\Neuron\Tests\Durable;

use Kinetis\Cache\DiscoveryContext;
use Kinetis\Console\CommandDiscovery;
use Kinetis\Console\Output;
use Kinetis\Console\CommandArguments;
use Kinetis\Neuron\Console\PruneRunsCommand;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * An application that installs kinetis/neuron and wires nothing gets two
 * commands in its listing, and nothing else: no package bootstrap binds
 * a durable service, and no package class declares a schedule.
 */
final class InertInstallTest extends TestCase
{
    private string $app;

    protected function setUp(): void
    {
        $package = \dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents("{$package}/composer.json"), true);
        $this->app = sys_get_temp_dir() . '/neuron-inert-' . bin2hex(random_bytes(4));

        mkdir("{$this->app}/vendor/composer", recursive: true);
        mkdir("{$this->app}/vendor/kinetis");
        mkdir("{$this->app}/src");
        symlink($package, "{$this->app}/vendor/kinetis/neuron");
        file_put_contents("{$this->app}/composer.json", json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        file_put_contents("{$this->app}/vendor/composer/installed.json", json_encode(['packages' => [[
            'name' => 'kinetis/neuron',
            'install-path' => '../kinetis/neuron',
            'autoload' => $composer['autoload'],
            'extra' => $composer['extra'],
        ]]]));
    }

    protected function tearDown(): void
    {
        unlink("{$this->app}/vendor/kinetis/neuron");
        unlink("{$this->app}/vendor/composer/installed.json");
        unlink("{$this->app}/composer.json");
        foreach (['vendor/composer', 'vendor/kinetis', 'vendor', 'src', ''] as $directory) {
            rmdir("{$this->app}/{$directory}");
        }
    }

    public function test_installing_the_package_adds_two_inert_commands_and_nothing_else(): void
    {
        $context = new DiscoveryContext($this->app);

        self::assertSame([], $context->packageBootstraps(), 'no package bootstrap binds a durable service');

        $classes = $context->packageClasses();
        self::assertEqualsCanonicalizing(
            ['Kinetis\Neuron\Console\PruneRunsCommand', 'Kinetis\Neuron\Console\RecoverRunsCommand'],
            $classes,
        );
        foreach ($classes as $class) {
            foreach (new ReflectionClass($class)->getAttributes() as $attribute) {
                self::assertStringNotContainsString('Schedule', $attribute->getName(), "{$class} schedules nothing");
            }
        }

        $registry = CommandDiscovery::discover($context);
        self::assertNotNull($registry->findCommand('neuron:recover-runs'));
        self::assertNotNull($registry->findCommand('neuron:prune-runs'));
    }

    public function test_prune_requires_an_age_with_a_unit(): void
    {
        $runs = new \ReflectionClass(\Kinetis\Neuron\Durable\AgentRuns::class)->newInstanceWithoutConstructor();
        $command = new PruneRunsCommand($runs, Output::forStreams(STDOUT, STDERR));

        foreach ([[], ['--older-than'], ['--older-than=30'], ['--older-than=0d'], ['--older-than=5w'], ['--older-than=-1d']] as $argv) {
            try {
                $command->run(CommandArguments::parse($argv));
                self::fail('prune ran with ' . json_encode($argv));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('--older-than', $e->getMessage());
            }
        }
    }
}
