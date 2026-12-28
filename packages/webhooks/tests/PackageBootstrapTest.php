<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Webhooks\PackageBootstrap;
use Kinetis\Webhooks\WebhookDelivery;
use PHPUnit\Framework\TestCase;

final class PackageBootstrapTest extends TestCase
{
    public function test_one_delivery_service_is_bound_for_the_process(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        self::assertInstanceOf(WebhookDelivery::class, $app->get(WebhookDelivery::class));
        self::assertSame($app->get(WebhookDelivery::class), $app->createRequestScope()->get(WebhookDelivery::class));
    }

    public function test_an_unusable_timeout_fails_at_registration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WEBHOOKS_TIMEOUT_SECONDS must be a positive number of seconds.');

        new PackageBootstrap()->register(new AppScope(), new Config(['WEBHOOKS_TIMEOUT_SECONDS' => '0']));
    }
}
