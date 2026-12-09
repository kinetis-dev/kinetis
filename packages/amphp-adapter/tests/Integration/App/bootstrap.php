<?php

declare(strict_types=1);

use Kinetis\AmphpAdapter\Tests\Integration\App\FixtureUsers;
use Kinetis\AmphpAdapter\Tests\Integration\App\SpanFileExporter;
use Kinetis\Auth\UserProviderInterface;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Telemetry\Instrumentation\OtelTelemetry;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * The integration application: two bearer tokens, and, when the test
 * names a span file, every finished span written to it as one JSON line.
 */
return static function (AppScope $app, Config $config): void {
    $app->instance(UserProviderInterface::class, new FixtureUsers());

    $spanFile = $config->get('KINETIS_TEST_SPAN_FILE');

    if ($spanFile !== null && $spanFile !== '') {
        Telemetry::global()->swap(new OtelTelemetry(new TracerProvider(new SimpleSpanProcessor(new SpanFileExporter($spanFile)))));
    }
};
