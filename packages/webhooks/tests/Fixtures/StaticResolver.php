<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Amp\Cancellation;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;

/**
 * Answers from a fixed table, an AAAA answer for every address holding a
 * colon, and records each name asked for.
 */
final class StaticResolver implements DnsResolver
{
    /** @var list<string> */
    public array $asked = [];

    /** @param array<string, list<string>> $answers */
    public function __construct(private readonly array $answers) {}

    public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
    {
        $this->asked[] = $name;
        $addresses = $this->answers[$name] ?? throw new DnsException("No records for {$name}");

        return array_map(
            static fn (string $address): DnsRecord => new DnsRecord($address, str_contains($address, ':') ? DnsRecord::AAAA : DnsRecord::A, 60),
            $addresses,
        );
    }

    public function query(string $name, int $type, ?Cancellation $cancellation = null): array
    {
        return array_values(array_filter($this->resolve($name), static fn (DnsRecord $record): bool => $record->getType() === $type));
    }
}
