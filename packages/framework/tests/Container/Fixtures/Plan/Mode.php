<?php

declare(strict_types=1);

namespace Kinetis\Tests\Container\Fixtures\Plan;

enum Mode: string
{
    case Fast = 'fast';
    case Safe = 'safe';
}
