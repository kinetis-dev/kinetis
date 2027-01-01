<?php

declare(strict_types=1);

namespace Kinetis\SearchOpenSearch;

use Kinetis\Search\AbstractSearchClient;
use Kinetis\Search\Exception\SearchRequestException;
use Kinetis\Search\SearchCall;
use Kinetis\Search\SearchClient;
use OpenSearch\Client;
use OpenSearch\Exception\HttpExceptionInterface;

/**
 * {@see SearchClient} over the official OpenSearch\Client: the five calls
 * an application can make against either engine, in this engine's terms.
 *
 * Only this engine's half of a call happens here. The parameters are
 * {@see AbstractSearchClient}'s, opensearch-php builds the request and
 * reads the response from them, and an HTTP error status the client
 * raised becomes a {@see SearchRequestException}; a request that never
 * completed is already a SearchNetworkException by the time it reaches
 * this class. Every response body is the cluster's own, untouched.
 *
 * The wrapped client stays available: kinetis/search-opensearch binds
 * OpenSearch\Client too, and an application that needs anything outside
 * these five calls injects that instead.
 */
final readonly class OpenSearchClient extends AbstractSearchClient
{
    public function __construct(private Client $client)
    {
    }

    #[\Override]
    protected function send(SearchCall $call, array $params): array
    {
        // opensearch-php types each endpoint's parameters as that
        // endpoint's own array shape. AbstractSearchClient assembles them,
        // but the shape belongs to the SearchCall arm rather than to
        // send()'s one parameter, so no signature here carries it.
        try {
            /** @var array<string, mixed> */
            return match ($call) {
                SearchCall::Index => $this->client->index($params), // @phpstan-ignore argument.type
                SearchCall::Get => $this->client->get($params), // @phpstan-ignore argument.type
                SearchCall::Delete => $this->client->delete($params), // @phpstan-ignore argument.type
                SearchCall::Search => $this->client->search($params), // @phpstan-ignore argument.type
                SearchCall::Bulk => $this->client->bulk($params), // @phpstan-ignore argument.type
            };
        } catch (HttpExceptionInterface $e) {
            throw SearchRequestException::status($e->getStatusCode(), $e);
        }
    }
}
