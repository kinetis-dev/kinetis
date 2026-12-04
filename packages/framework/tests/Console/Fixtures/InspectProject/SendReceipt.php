<?php

declare(strict_types=1);

namespace Kinetis\Tests\Console\Fixtures\InspectProject;

use Kinetis\Events\Listener;

final class SendReceipt
{
    #[Listener]
    public function onOrderPlaced(OrderPlaced $event): void {}
}
