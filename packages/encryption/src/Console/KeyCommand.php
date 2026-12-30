<?php

declare(strict_types=1);

namespace Kinetis\Encryption\Console;

use Kinetis\Console\Attributes\Command;
use Kinetis\Console\Output;
use Kinetis\Encryption\Encrypter;

/**
 * Prints a new key as an `ENCRYPTION_KEY=` line and writes nothing.
 * Runs without the bootstrap chain, so it works while the configured
 * keys are missing or invalid.
 */
final readonly class KeyCommand
{
    public function __construct(
        private Output $output,
    ) {}

    #[Command('encryption:key', description: 'Print a new ENCRYPTION_KEY line', bootstrap: false)]
    public function run(): int
    {
        $this->output->line('ENCRYPTION_KEY=' . Encrypter::generateKey());

        return 0;
    }
}
