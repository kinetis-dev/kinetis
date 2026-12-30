<?php

declare(strict_types=1);

namespace Kinetis\Encryption\Tests;

use Kinetis\Config\Config;
use Kinetis\Console\CommandRegistry;
use Kinetis\Console\Output;
use Kinetis\Encryption\Console\KeyCommand;
use Kinetis\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;

final class KeyCommandTest extends TestCase
{
    public function test_the_command_is_registered_to_run_without_the_bootstrap_chain(): void
    {
        $registry = new CommandRegistry();
        $registry->register(KeyCommand::class);

        $command = $registry->findCommand('encryption:key');

        self::assertNotNull($command);
        self::assertFalse($command->bootstrap);
        self::assertFalse($command->takesArguments);
    }

    public function test_it_prints_one_usable_encryption_key_line(): void
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exitCode = new KeyCommand(new Output($stdout, $stderr, false, false))->run();

        rewind($stdout);
        $printed = (string) stream_get_contents($stdout);
        rewind($stderr);

        self::assertSame(0, $exitCode);
        self::assertSame('', stream_get_contents($stderr));
        self::assertMatchesRegularExpression('/^ENCRYPTION_KEY=[A-Za-z0-9_-]{43}\n$/D', $printed);

        $encrypter = Encrypter::fromConfig(new Config(['ENCRYPTION_KEY' => substr(trim($printed), strlen('ENCRYPTION_KEY='))]));
        self::assertNotNull($encrypter);
        self::assertSame('x', $encrypter->decrypt($encrypter->encrypt('x', 'test'), 'test'));
    }
}
