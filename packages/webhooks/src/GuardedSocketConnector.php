<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use Amp\Cancellation;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use Kinetis\Webhooks\Exception\DeniedDestination;

use function Amp\Dns\dnsResolver;

/**
 * The SSRF guard: an amphp SocketConnector that resolves a host itself
 * and dials only an address it has vetted.
 *
 * A hostname is resolved for both A and AAAA records through amphp/dns,
 * which suspends the calling Fiber, and is refused when ANY record is a
 * denied address (see AddressPolicy), so a name that answers with one
 * public and one internal address cannot be steered to the internal one.
 * An IP-literal host is vetted the same way; DnsSocketConnector would
 * otherwise dial a literal without resolving it. The connection then
 * goes to `tcp://<vetted address>:<port>` with the caller's own
 * ConnectContext, so the TLS peer name and SNI amphp's connection
 * factory derived from the URL host are unchanged.
 *
 * $allowPrivateNetworks admits every address, for development and tests
 * against receivers on a private network. It is the one place
 * WEBHOOKS_ALLOW_PRIVATE_NETWORKS is read from, WebhookDelivery's
 * https-only rule included.
 *
 * Holds no request state: one instance serves every delivery in the
 * process.
 */
final readonly class GuardedSocketConnector implements SocketConnector
{
    public function __construct(
        public bool $allowPrivateNetworks = false,
        private ?DnsResolver $resolver = null,
        private SocketConnector $connector = new DnsSocketConnector(),
    ) {}

    #[\Override]
    public function connect(
        SocketAddress|string $uri,
        ?ConnectContext $context = null,
        ?Cancellation $cancellation = null,
    ): Socket {
        $uri = $uri instanceof SocketAddress ? 'tcp://' . $uri->toString() : $uri;

        if (preg_match('#^tcp://(\[[^\]]+]|[^:/\[\]]+):(\d{1,5})$#D', $uri, $matches) !== 1) {
            throw DeniedDestination::socket($uri);
        }

        [, $host, $port] = $matches;
        $failure = null;

        foreach ($this->resolve($host, $cancellation) as $address) {
            $target = str_contains($address, ':') ? "tcp://[{$address}]:{$port}" : "tcp://{$address}:{$port}";

            try {
                return $this->connector->connect($target, $context, $cancellation);
            } catch (ConnectException $e) {
                $failure = $e;
            }
        }

        \assert($failure !== null);

        throw $failure;
    }

    /**
     * The addresses $host may be dialled at, IPv4 first, each vetted.
     * $host is a hostname or an IP literal, brackets allowed.
     *
     * @return non-empty-list<string>
     *
     * @throws DeniedDestination when any address is denied
     * @throws ConnectException when the name does not resolve
     */
    public function resolve(string $host, ?Cancellation $cancellation = null): array
    {
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$literal];
        } else {
            try {
                $records = ($this->resolver ?? dnsResolver())->resolve($host, null, $cancellation);
            } catch (DnsException $e) {
                throw new ConnectException("DNS resolution for {$host} failed: {$e->getMessage()}", previous: $e);
            }

            usort($records, static fn (DnsRecord $a, DnsRecord $b): int => $a->getType() <=> $b->getType());
            $addresses = array_map(static fn (DnsRecord $record): string => $record->getValue(), $records);
        }

        if (!$this->allowPrivateNetworks) {
            foreach ($addresses as $address) {
                if (AddressPolicy::isDenied($address)) {
                    throw DeniedDestination::address($host, $address);
                }
            }
        }

        return $addresses;
    }
}
