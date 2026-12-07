<?php

declare(strict_types=1);

namespace Kinetis\EventSourcing\Tests\Fixtures;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Upcasting\Upcaster;

/** An earlier OrderPlaced stored its customer under "client". */
final readonly class ClientRenamedToCustomer implements Upcaster
{
    #[\Override]
    public function upcast(array $message): array
    {
        if (($message['headers'][Header::EVENT_TYPE] ?? null) === 'kinetis.event_sourcing.tests.fixtures.order_placed'
            && isset($message['payload']['client'])) {
            $message['payload']['customer'] = $message['payload']['client'];
            unset($message['payload']['client']);
        }

        return $message;
    }
}
