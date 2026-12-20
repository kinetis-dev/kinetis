<?php

declare(strict_types=1);

namespace Kinetis\AmphpAdapter\Tests;

use Kinetis\Persistence\SqlConnectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * `bin/kinetis-amphp` writes the runtime value out, since this package
 * does not depend on kinetis/persistence; this holds it to the constant
 * the database layer compares against.
 */
final class EntrypointTest extends TestCase
{
    public function test_the_entrypoint_sets_the_resident_event_loop_runtime_everywhere_configuration_is_read(): void
    {
        $value = SqlConnectionFactory::RESIDENT_EVENT_LOOP_RUNTIME;
        $entrypoint = (string) file_get_contents(dirname(__DIR__) . '/bin/kinetis-amphp');

        self::assertStringContainsString("putenv('KINETIS_RUNTIME={$value}');", $entrypoint);
        self::assertStringContainsString("\$_ENV['KINETIS_RUNTIME'] = '{$value}';", $entrypoint);
        self::assertStringContainsString("\$_SERVER['KINETIS_RUNTIME'] = '{$value}';", $entrypoint);
    }
}
