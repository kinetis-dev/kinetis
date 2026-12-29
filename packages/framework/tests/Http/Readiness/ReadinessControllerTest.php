<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http\Readiness;

use Error;
use Kinetis\Cache\BootSequence;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Http\Kernel;
use Kinetis\Http\Readiness\ReadinessChecks;
use Kinetis\Http\Readiness\ReadinessController;
use Kinetis\Http\Routing\Router;
use Kinetis\Runtime\AppEnvironment;
use Kinetis\Tests\Fixtures\InMemoryLogger;
use Kinetis\Tests\Fixtures\ThrowingLogger;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use RuntimeException;

/**
 * Through a real Kernel over an AppScope assembled by BootSequence, the
 * path every entry point takes, so the checks a package bootstrap adds
 * are the ones the route probes.
 */
final class ReadinessControllerTest extends TestCase
{
    private InMemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = new InMemoryLogger();
    }

    /**
     * @param array<string, string> $config
     * @param list<class-string> $packageBootstraps
     */
    private function app(array $config = [], array $packageBootstraps = []): AppScope
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config($config));
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $this->logger);
        BootSequence::run($app, __DIR__, new Config($config), new EventListenerRegistry(), [], $packageBootstraps);

        return $app;
    }

    private static function get(AppScope $app): ResponseInterface
    {
        $router = new Router();
        $router->register(ReadinessController::class);

        return new Kernel($app, $router)->handle(new ServerRequest('GET', '/__kinetis/ready'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    public function test_no_checks_answers_ready(): void
    {
        $app = $this->app();
        $app->boot();

        $response = self::get($app);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ready'], self::body($response));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
    }

    public function test_a_check_added_by_a_package_bootstrap_is_probed(): void
    {
        $app = $this->app(packageBootstraps: [AddsCheckBootstrap::class]);
        $app->boot();

        self::assertSame(200, self::get($app)->getStatusCode());
    }

    public function test_a_failing_check_answers_unready_naming_it_and_nothing_else(): void
    {
        $app = $this->app(['READY_FIXTURE_DOWN' => '1'], [AddsCheckBootstrap::class]);
        $app->boot();

        $response = self::get($app);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'unready', 'failed' => ['fixture']], self::body($response));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString('secret-detail', (string) $response->getBody());
        self::assertSame('fixture is down: secret-detail', $this->logger->records[0]['context']['message']);
    }

    public function test_an_error_thrown_by_a_check_answers_503_not_500(): void
    {
        $app = $this->app();
        /** @var ReadinessChecks $checks */
        $checks = $app->get(ReadinessChecks::class);
        $checks->add(new CallbackCheck('typo', static function (): void {
            throw new Error('Call to undefined function');
        }));
        $app->boot();

        $response = self::get($app);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'unready', 'failed' => ['typo']], self::body($response));
    }

    public function test_boot_with_checks_registered_leaves_no_loop_watcher_and_runs_no_check(): void
    {
        $before = EventLoop::getIdentifiers();
        $started = new CallbackCheck('counted', static function (): void {});

        $app = $this->app(packageBootstraps: [AddsCheckBootstrap::class]);
        /** @var ReadinessChecks $checks */
        $checks = $app->get(ReadinessChecks::class);
        $checks->add($started);
        $app->boot();

        self::assertSame($before, EventLoop::getIdentifiers());
        self::assertSame(0, $started->starts);
    }

    /**
     * Every warning this probe logs (a throwing check, a check that misses
     * the deadline, and that check still outstanding on the next probe)
     * goes to a logger that throws. The pool Fibers and the deadline
     * callback must contain it: the probe still answers 503 naming both,
     * and nothing escapes the event loop.
     */
    public function test_a_throwing_logger_changes_no_outcome_and_escapes_nothing(): void
    {
        $logger = new ThrowingLogger();
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $app->instance(AppEnvironment::class, AppEnvironment::Production);
        $app->instance(LoggerInterface::class, $logger);
        BootSequence::run($app, __DIR__, new Config([]), new EventListenerRegistry(), [], []);
        /** @var ReadinessChecks $checks */
        $checks = $app->get(ReadinessChecks::class);
        $checks->add(new CallbackCheck('broken', static function (): void {
            throw new RuntimeException('down');
        }));
        $checks->add(new CallbackCheck('hung', static function (): void {
            EventLoop::getSuspension()->suspend();
        }));
        $app->boot();

        $first = self::get($app);

        self::assertSame(503, $first->getStatusCode());
        self::assertSame(['status' => 'unready', 'failed' => ['broken', 'hung']], self::body($first));

        $suspension = EventLoop::getSuspension();
        EventLoop::delay(ReadinessChecks::REUSE + 0.1, static function () use ($suspension): void {
            $suspension->resume();
        });
        $suspension->suspend();

        $second = self::get($app);

        self::assertSame(503, $second->getStatusCode());
        self::assertSame(['status' => 'unready', 'failed' => ['broken', 'hung']], self::body($second));
        self::assertSame(
            [
                'Readiness check "{check}" failed: {message}',
                'Readiness check "{check}" did not finish within {deadline} s.',
                'Readiness check "{check}" is still running from an earlier probe.',
                'Readiness check "{check}" failed: {message}',
            ],
            array_column($logger->entries, 'message'),
        );
    }
}
