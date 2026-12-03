<?php

declare(strict_types=1);

namespace Kinetis\Broadcasting\Tests;

use InvalidArgumentException;
use Kinetis\Broadcasting\BroadcastChannelRegistry;
use Kinetis\Broadcasting\ChannelAuthorization;
use Kinetis\Broadcasting\ChannelAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\FakeCurrentUser;
use Kinetis\Broadcasting\Tests\Fixtures\MalformedPresenceAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\OrderChannelAuthorizer;
use Kinetis\Broadcasting\Tests\Fixtures\TeamPresenceAuthorizer;
use Kinetis\Container\AppScope;
use Kinetis\Http\CurrentUserInterface;
use PHPUnit\Framework\TestCase;

final class ChannelAuthorizerTest extends TestCase
{
    public function test_an_owning_user_is_allowed_on_a_private_channel(): void
    {
        self::assertSame(ChannelAuthorization::Allowed, $this->authorizer('7')->authorize('private-orders.42'));
    }

    public function test_a_refusing_authorizer_is_denied(): void
    {
        self::assertSame(ChannelAuthorization::Denied, $this->authorizer('8')->authorize('private-orders.42'));
    }

    public function test_an_unregistered_channel_has_no_authorizer(): void
    {
        self::assertSame(ChannelAuthorization::NoAuthorizer, $this->authorizer('7')->authorize('private-invoices.1'));
    }

    public function test_an_authorizer_taking_the_user_requires_authentication_on_an_anonymous_request(): void
    {
        self::assertSame(ChannelAuthorization::AuthenticationRequired, $this->authorizer(null)->authorize('private-orders.42'));
    }

    public function test_an_allowed_presence_channel_returns_its_presence_data(): void
    {
        self::assertSame(['user_id' => '7'], $this->authorizer('7')->authorize('presence-team.3'));
    }

    /**
     * The same authorizer answers `true`-style for a private name: the
     * prefix, not the authorizer, selects which result is a grant.
     */
    public function test_a_private_name_whose_authorizer_returns_presence_data_is_denied(): void
    {
        self::assertSame(ChannelAuthorization::Denied, $this->authorizer('7')->authorize('private-team.3'));
    }

    public function test_presence_data_without_a_user_id_is_denied(): void
    {
        self::assertSame(ChannelAuthorization::Denied, $this->authorizer('7')->authorize('presence-malformed.1'));
    }

    public function test_a_presence_authorizer_returning_true_is_denied(): void
    {
        self::assertSame(ChannelAuthorization::Denied, $this->authorizer('7')->authorize('presence-orders.42'));
    }

    public function test_a_public_channel_is_not_authorized_here(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->authorizer('7')->authorize('orders.42');
    }

    public function test_guarded_and_presence_names_are_recognised_by_prefix(): void
    {
        self::assertTrue(ChannelAuthorizer::isGuarded('private-a'));
        self::assertTrue(ChannelAuthorizer::isGuarded('presence-a'));
        self::assertFalse(ChannelAuthorizer::isGuarded('a'));
        self::assertTrue(ChannelAuthorizer::isPresence('presence-a'));
        self::assertFalse(ChannelAuthorizer::isPresence('private-a'));
    }

    private function authorizer(?string $userId): ChannelAuthorizer
    {
        $app = new AppScope();
        $registry = new BroadcastChannelRegistry();
        $registry->register(OrderChannelAuthorizer::class);
        $registry->register(TeamPresenceAuthorizer::class);
        $registry->register(MalformedPresenceAuthorizer::class);
        $app->instance(BroadcastChannelRegistry::class, $registry);
        $app->boot();
        $scope = $app->createRequestScope();

        if ($userId !== null) {
            $scope->instance(CurrentUserInterface::class, new FakeCurrentUser($userId));
        }

        return new ChannelAuthorizer($scope, $registry);
    }
}
