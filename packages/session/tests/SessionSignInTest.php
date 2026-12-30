<?php

declare(strict_types=1);

namespace Kinetis\Session\Tests;

use Kinetis\Session\Session;
use Kinetis\Session\Tests\Fixtures\RecordingSessionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionSignInTest extends TestCase
{
    private const string ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_nobody_is_signed_in_by_default(): void
    {
        $session = new Session(new RecordingSessionStore(), null);

        self::assertNull($session->userId());
        self::assertNull($session->authenticatedAt());
    }

    public function test_sign_in_rotates_the_id_and_records_the_user_and_time(): void
    {
        $store = new RecordingSessionStore();
        $store->seed(self::ID, ['_csrf' => 'pre-sign-in-token', 'theme' => 'dark']);
        $session = new Session($store, self::ID);

        $before = \time();
        $session->signIn(42);
        $after = \time();

        self::assertNotSame(self::ID, $session->id());
        self::assertSame(42, $session->userId());
        self::assertGreaterThanOrEqual($before, $session->authenticatedAt());
        self::assertLessThanOrEqual($after, $session->authenticatedAt());
        self::assertNotSame('pre-sign-in-token', $session->csrfToken());
        self::assertSame('dark', $session->get('theme'));

        self::assertTrue($session->commit(60));
        self::assertNull($store->read(self::ID), 'the pre-sign-in id is retired at commit');

        $next = new Session($store, $session->id());
        self::assertSame(42, $next->userId());
    }

    public function test_a_string_user_id_survives_the_store(): void
    {
        $store = new RecordingSessionStore();
        $session = new Session($store, null);
        $session->signIn('user-7');
        $session->commit(60);

        self::assertSame('user-7', new Session($store, $session->id())->userId());
    }

    public function test_sign_in_drops_every_pending_passkey_ceremony(): void
    {
        $store = new RecordingSessionStore();
        $store->seed(self::ID, [
            '_passkeys.registration' => ['challenge' => 'r'],
            '_passkeys.login' => ['challenge' => 'l'],
            '_passkeysish' => 'kept',
        ]);
        $session = new Session($store, self::ID);

        $session->signIn(1);

        self::assertFalse($session->has('_passkeys.registration'));
        self::assertFalse($session->has('_passkeys.login'));
        self::assertSame('kept', $session->get('_passkeysish'));
    }

    public function test_all_hides_the_sign_in_record(): void
    {
        $session = new Session(new RecordingSessionStore(), null);
        $session->set('theme', 'dark');
        $session->signIn(1);

        self::assertSame(['theme' => 'dark'], $session->all());
    }

    public function test_destroy_signs_out(): void
    {
        $session = new Session(new RecordingSessionStore(), null);
        $session->signIn(1);
        $session->destroy();

        self::assertNull($session->userId());
        self::assertNull($session->authenticatedAt());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedRecords(): iterable
    {
        yield 'not an array' => ['7'];
        yield 'no id' => [['at' => 1]];
        yield 'float id' => [['id' => 1.5, 'at' => 1]];
        yield 'no time' => [['id' => 7]];
        yield 'string time' => [['id' => 7, 'at' => '1']];
    }

    #[DataProvider('malformedRecords')]
    public function test_a_malformed_sign_in_record_reads_as_signed_out(mixed $record): void
    {
        $store = new RecordingSessionStore();
        $store->seed(self::ID, ['_auth' => $record]);
        $session = new Session($store, self::ID);

        self::assertNull($session->userId());
        self::assertNull($session->authenticatedAt());
    }
}
