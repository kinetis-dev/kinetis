<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Http\Routing\Router;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Passkeys\PasskeySettings;
use Kinetis\Passkeys\Tests\Fixtures\InMemoryPasskeyStore;
use Kinetis\Passkeys\Tests\Fixtures\InMemorySessionStore;
use Kinetis\Passkeys\Tests\Fixtures\PasskeyLoginFixtureController;
use Kinetis\Passkeys\Tests\Fixtures\RecordingLogger;
use Kinetis\Passkeys\Tests\Fixtures\SoftwareAuthenticator;
use Kinetis\Session\Session;
use Kinetis\Session\SessionStoreInterface;
use Kinetis\Testing\TestApplication;
use PHPUnit\Framework\TestCase;

/**
 * Through a real Kernel and SessionMiddleware: a rejected login answers
 * with a returned 401, so the session commit persists the removal of the
 * challenge, and the same options cannot be answered again.
 */
final class PasskeyLoginKernelTest extends TestCase
{
    public function test_a_rejected_login_leaves_its_challenge_spent_in_the_stored_session(): void
    {
        $sessions = new InMemorySessionStore();
        $passkeys = new InMemoryPasskeyStore();
        $ceremonies = new PasskeyCeremonies(
            new PasskeySettings('example.com', ['https://example.com']),
            $passkeys,
            new RecordingLogger(),
        );

        $authenticator = new SoftwareAuthenticator();
        $registration = new Session(new InMemorySessionStore(), null);
        $options = $ceremonies->registrationOptions($registration, 7, 'alice', 'Alice');
        self::assertNotNull($ceremonies->register($registration, 7, $authenticator->register($options), 'Laptop'));

        $app = new AppScope();
        $app->instance(Config::class, new Config(['SESSION_SECURE' => 'false']));
        $app->instance(SessionStoreInterface::class, $sessions);
        $app->instance(PasskeyCeremonies::class, $ceremonies);
        $router = new Router();
        $router->register(PasskeyLoginFixtureController::class);
        $client = TestApplication::withRouter($router, $app)->client();

        $first = $client->get('/passkeys/login/options');
        $first->assertOk();
        $cookie = \explode(';', $first->getHeaderLine('Set-Cookie'))[0];
        $sessionId = \substr($cookie, \strlen('kinetis_session='));
        $loginOptions = \json_decode((string) $first->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($loginOptions);
        self::assertArrayHasKey('_passkeys.login', $sessions->sessions[$sessionId]);

        $forged = \json_encode($authenticator->login($loginOptions, ['origin' => 'https://evil.example']), JSON_THROW_ON_ERROR);
        $client->raw('POST', '/passkeys/login', $forged, ['Cookie' => $cookie, 'Content-Type' => 'application/json'])
            ->assertStatus(401);

        self::assertArrayHasKey($sessionId, $sessions->sessions);
        self::assertArrayNotHasKey('_passkeys.login', $sessions->sessions[$sessionId]);

        $genuine = \json_encode($authenticator->login($loginOptions), JSON_THROW_ON_ERROR);
        $client->raw('POST', '/passkeys/login', $genuine, ['Cookie' => $cookie, 'Content-Type' => 'application/json'])
            ->assertStatus(401);

        // Control: the same genuine answer to fresh options signs in.
        $fresh = \json_decode((string) $client->get('/passkeys/login/options', [], ['Cookie' => $cookie])->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($fresh);
        $answer = \json_encode($authenticator->login($fresh), JSON_THROW_ON_ERROR);
        $client->raw('POST', '/passkeys/login', $answer, ['Cookie' => $cookie, 'Content-Type' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('userId', 7);
    }
}
