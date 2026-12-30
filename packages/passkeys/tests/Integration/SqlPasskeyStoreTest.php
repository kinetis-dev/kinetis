<?php

declare(strict_types=1);

namespace Kinetis\Passkeys\Tests\Integration;

use InvalidArgumentException;
use Kinetis\Migrations\Migration;
use Kinetis\Passkeys\Passkey;
use Kinetis\Passkeys\PasskeyCeremonies;
use Kinetis\Passkeys\PasskeySettings;
use Kinetis\Passkeys\Store\SqlPasskeyStore;
use Kinetis\Passkeys\Tests\Fixtures\InMemorySessionStore;
use Kinetis\Passkeys\Tests\Fixtures\RecordingLogger;
use Kinetis\Passkeys\Tests\Fixtures\SoftwareAuthenticator;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;
use Kinetis\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SqlPasskeyStore against real MySQL and PostgreSQL, on the shipped
 * migration stubs: the unique violation, MySQL's changed-row count, the
 * record JSON round trip and user ID types are backend behaviour.
 *
 * Environment-gated on MYSQL_HOST and POSTGRES_HOST.
 */
final class SqlPasskeyStoreTest extends TestCase
{
    /** @var list<SqlLink> */
    private array $links = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            $link->close();
        }

        $this->links = [];
    }

    /** @return iterable<string, array{'mysql'|'pgsql'}> */
    public static function dialects(): iterable
    {
        yield 'MySQL' => ['mysql'];
        yield 'PostgreSQL' => ['pgsql'];
    }

    /** @param 'mysql'|'pgsql' $dialect */
    #[DataProvider('dialects')]
    public function test_a_ceremony_registers_and_signs_in_through_the_table(string $dialect): void
    {
        $link = $this->connect($dialect);
        $store = new SqlPasskeyStore($link);
        $ceremonies = new PasskeyCeremonies(new PasskeySettings('example.com', ['https://example.com']), $store, new RecordingLogger());
        $authenticator = new SoftwareAuthenticator();
        $session = new Session(new InMemorySessionStore(), null);

        $options = $ceremonies->registrationOptions($session, 42, 'alice', 'Alice');
        $passkey = $ceremonies->register($session, 42, $authenticator->register($options), 'Laptop');
        self::assertNotNull($passkey);

        $row = $link->execute('SELECT credential_id, user_id, user_handle, name FROM kinetis_passkeys WHERE id = ?', [$passkey->id])->fetchRow();
        self::assertSame([
            'credential_id' => SoftwareAuthenticator::encode($authenticator->credentialId),
            'user_id' => '42',
            'user_handle' => SoftwareAuthenticator::encode((string) $authenticator->userHandle),
            'name' => 'Laptop',
        ], $row);

        self::assertSame(42, $ceremonies->login($session, $authenticator->login($ceremonies->loginOptions($session))));

        $stored = $store->find($authenticator->credentialId);
        self::assertNotNull($stored);
        self::assertSame(42, $stored->userId);
        self::assertSame(1, $stored->record->counter);
        self::assertTrue($stored->record->backupEligible);
        self::assertSame($passkey->record->credentialPublicKey, $stored->record->credentialPublicKey);
        self::assertSame($authenticator->userHandle, $stored->record->userHandle);
        self::assertNotNull($stored->lastUsedAt);

        $this->assertNull($ceremonies->login($session, $authenticator->login($ceremonies->loginOptions($session), ['counter' => 1])));
    }

    /** @param 'mysql'|'pgsql' $dialect */
    #[DataProvider('dialects')]
    public function test_a_duplicate_credential_is_refused_by_the_primary_key(string $dialect): void
    {
        $store = new SqlPasskeyStore($this->connect($dialect));
        $passkey = $this->passkey(7, 'Phone');

        self::assertTrue($store->add($passkey));
        self::assertFalse($store->add(new Passkey(8, 'Other', $passkey->record, \time())));
        self::assertCount(1, $store->forUser(7));
        self::assertSame([], $store->forUser(8));
    }

    /** @param 'mysql'|'pgsql' $dialect */
    #[DataProvider('dialects')]
    public function test_user_ids_keep_their_type_and_scope_every_change(string $dialect): void
    {
        $store = new SqlPasskeyStore($this->connect($dialect));
        $first = $this->passkey(7, 'Phone', 100);
        $second = $this->passkey(7, 'Laptop', 200);
        $text = $this->passkey('u-7', 'Key', 300);
        $padded = $this->passkey('007', 'Old', 400);

        foreach ([$second, $first, $text, $padded] as $passkey) {
            self::assertTrue($store->add($passkey));
        }

        self::assertSame([$first->id, $second->id], \array_map(static fn (Passkey $p): string => $p->id, $store->forUser(7)));
        self::assertSame(7, $store->forUser(7)[0]->userId);
        self::assertSame('u-7', $store->forUser('u-7')[0]->userId);
        self::assertSame('007', $store->forUser('007')[0]->userId);
        self::assertSame(100, $store->forUser(7)[0]->createdAt);
        self::assertNull($store->forUser(7)[0]->lastUsedAt);

        self::assertFalse($store->rename('u-7', $first->id, 'Stolen'));
        self::assertTrue($store->rename(7, $first->id, 'Work phone'));
        self::assertTrue($store->rename(7, $first->id, 'Work phone'), 'renaming to the current name still finds the row');
        self::assertSame('Work phone', $store->forUser(7)[0]->name);

        self::assertFalse($store->delete('u-7', $first->id));
        self::assertTrue($store->delete(7, $first->id));
        self::assertFalse($store->delete(7, $first->id));
        self::assertNull($store->find($first->record->publicKeyCredentialId));
        self::assertNotNull($store->find($second->record->publicKeyCredentialId));
    }

    /** @param 'mysql'|'pgsql' $dialect */
    #[DataProvider('dialects')]
    public function test_usage_updates_the_record_and_time(string $dialect): void
    {
        $store = new SqlPasskeyStore($this->connect($dialect));
        $passkey = $this->passkey(7, 'Phone');
        $store->add($passkey);

        $record = $passkey->record;
        $record->counter = 9;
        $record->backupStatus = false;
        $store->updateUsage($passkey->id, $record, 1_800_000_000);

        $stored = $store->find($record->publicKeyCredentialId);
        self::assertNotNull($stored);
        self::assertSame(9, $stored->record->counter);
        self::assertFalse($stored->record->backupStatus);
        self::assertSame(1_800_000_000, $stored->lastUsedAt);
    }

    /** @param 'mysql'|'pgsql' $dialect */
    #[DataProvider('dialects')]
    public function test_a_name_outside_the_column_is_refused_before_the_query(string $dialect): void
    {
        $store = new SqlPasskeyStore($this->connect($dialect));
        $passkey = $this->passkey(7, 'Phone');
        $store->add($passkey);

        self::assertTrue($store->rename(7, $passkey->id, \str_repeat('é', 255)));

        $this->expectException(InvalidArgumentException::class);
        $store->rename(7, $passkey->id, \str_repeat('é', 256));
    }

    /** A real record, made by registering a software authenticator. */
    private function passkey(string|int $userId, string $name, ?int $createdAt = null): Passkey
    {
        $store = new \Kinetis\Passkeys\Tests\Fixtures\InMemoryPasskeyStore();
        $ceremonies = new PasskeyCeremonies(new PasskeySettings('example.com', ['https://example.com']), $store, new RecordingLogger());
        $session = new Session(new InMemorySessionStore(), null);
        $options = $ceremonies->registrationOptions($session, $userId, 'user', 'User');
        $registered = $ceremonies->register($session, $userId, new SoftwareAuthenticator()->register($options), $name);
        self::assertNotNull($registered);

        return new Passkey($userId, $name, $registered->record, $createdAt ?? \time());
    }

    /** @param 'mysql'|'pgsql' $dialect */
    private function connect(string $dialect): SqlLink
    {
        $variable = $dialect === 'mysql' ? 'MYSQL_HOST' : 'POSTGRES_HOST';
        $host = \getenv($variable);

        if ($host === false || $host === '') {
            self::markTestSkipped("{$variable} is not set; real-backend tests are environment-gated.");
        }

        $link = $dialect === 'mysql'
            ? new MysqliAsyncClient($host, \getenv('MYSQL_USER') ?: 'testuser', \getenv('MYSQL_PASSWORD') ?: 'testpass', \getenv('MYSQL_DATABASE') ?: 'testdb', (int) (\getenv('MYSQL_PORT') ?: 3306))
            : new PgsqlAsyncClient($host, \getenv('POSTGRES_USER') ?: 'testuser', \getenv('POSTGRES_PASSWORD') ?: 'testpass', \getenv('POSTGRES_DATABASE') ?: 'testdb', (int) (\getenv('POSTGRES_PORT') ?: 5432));
        $this->links[] = $link;

        $link->query('DROP TABLE IF EXISTS kinetis_passkeys');
        /** @var Migration $migration */
        $migration = require __DIR__ . "/../../resources/migrations/create_kinetis_passkeys_table.{$dialect}.php.stub";
        $migration->up($link);

        return $link;
    }
}
