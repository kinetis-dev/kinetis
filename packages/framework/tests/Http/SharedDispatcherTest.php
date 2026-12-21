<?php

declare(strict_types=1);

namespace Kinetis\Tests\Http;

use Fiber;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\Dispatcher;
use Kinetis\Http\Routing\RouteMatch;
use Kinetis\Http\Routing\Router;
use Kinetis\Tests\Http\Fixtures\Pause;
use Kinetis\Tests\Http\Fixtures\ScopedValue;
use Kinetis\Tests\Http\Fixtures\ScopeEchoController;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The Kernel dispatches every request through one Dispatcher, handing
 * each call its own RequestScope; nothing a call resolves may come from
 * another request's scope.
 */
final class SharedDispatcherTest extends TestCase
{
    public function test_consecutive_requests_each_resolve_from_their_own_scope(): void
    {
        [$app, $dispatcher, $match, $plan] = self::setUpDispatch();

        foreach (['first', 'second'] as $label) {
            $response = $dispatcher->dispatchIn(self::scope($app, $label), $plan, $match, new ServerRequest('GET', '/echo'));

            self::assertSame(['argument' => $label, 'controller' => $label], json_decode((string) $response->getBody(), true));
        }
    }

    /**
     * The first request is suspended after its scope supplied the Pause
     * and before it resolves its ScopedValue and its controller, and the
     * second runs to completion meanwhile; were the scope kept on the
     * instance, the first would finish on the second's.
     */
    public function test_interleaved_requests_each_resolve_from_their_own_scope(): void
    {
        [$app, $dispatcher, $match, $plan] = self::setUpDispatch();
        $request = new ServerRequest('GET', '/echo');

        $first = new Fiber(static fn () => $dispatcher->dispatchIn(self::scope($app, 'first'), $plan, $match, $request));
        $first->start();
        self::assertTrue($first->isSuspended());

        $second = new Fiber(static fn () => $dispatcher->dispatchIn(self::scope($app, 'second'), $plan, $match, $request));
        $second->start();
        self::assertTrue($second->isSuspended());
        $second->resume();

        $first->resume();

        self::assertSame(['argument' => 'first', 'controller' => 'first'], json_decode((string) $first->getReturn()->getBody(), true));
        self::assertSame(['argument' => 'second', 'controller' => 'second'], json_decode((string) $second->getReturn()->getBody(), true));
    }

    /**
     * @return array{AppScope, Dispatcher, RouteMatch, list<array<string, mixed>>}
     */
    private static function setUpDispatch(): array
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(ScopeEchoController::class);
        $match = $router->match('GET', '/echo');
        $plan = Dispatcher::derivePlan(new ReflectionMethod(ScopeEchoController::class, 'echo'), $match->route);

        // Built on AppScope, as the Kernel builds its own: a call
        // resolving from it instead of the scope it was given fails, since
        // AppScope cannot supply a ScopedValue.
        return [$app, new Dispatcher($app), $match, $plan];
    }

    private static function scope(AppScope $app, string $label): RequestScope
    {
        $scope = $app->createRequestScope();
        $scope->instance(ScopedValue::class, new ScopedValue($label));
        $scope->bind(Pause::class, static function (): Pause {
            if (Fiber::getCurrent() !== null) {
                Fiber::suspend();
            }

            return new Pause();
        });

        return $scope;
    }
}
