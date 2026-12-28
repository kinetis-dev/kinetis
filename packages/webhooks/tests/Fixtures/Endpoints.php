<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Kinetis\Webhooks\WebhookEndpoint;
use Kinetis\Webhooks\WebhookEndpoints;

final class Endpoints implements WebhookEndpoints
{
    /** @var array<string, WebhookEndpoint> */
    public array $endpoints = [];

    /** @var list<string> */
    public array $gone = [];

    public function find(string $endpointId): ?WebhookEndpoint
    {
        return $this->endpoints[$endpointId] ?? null;
    }

    public function gone(string $endpointId): void
    {
        $this->gone[] = $endpointId;
        unset($this->endpoints[$endpointId]);
    }
}
