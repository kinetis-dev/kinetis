<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Readiness;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Http\Readiness\ReadinessChecks;
use RuntimeException;

/**
 * Adds one readiness check from register(), the way a package does,
 * failing when READY_FIXTURE_DOWN is set in the Config it receives.
 */
final class AddsCheckBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $down = $config->get('READY_FIXTURE_DOWN') !== null;

        /** @var ReadinessChecks $checks */
        $checks = $app->get(ReadinessChecks::class);
        $checks->add(new CallbackCheck('fixture', static function () use ($down): void {
            if ($down) {
                throw new RuntimeException('fixture is down: secret-detail');
            }
        }));
    }
}
