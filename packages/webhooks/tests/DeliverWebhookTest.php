<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests;

use Kinetis\Container\AppScope;
use Kinetis\Events\EventListenerRegistry;
use Kinetis\Queue\Exception\RetryLater;
use Kinetis\Queue\QueueWorker;
use Kinetis\Webhooks\DeliverWebhook;
use Kinetis\Webhooks\Events\WebhookDelivered;
use Kinetis\Webhooks\Events\WebhookDeliveryFailed;
use Kinetis\Webhooks\Events\WebhookFailure;
use Kinetis\Webhooks\GuardedSocketConnector;
use Kinetis\Webhooks\StandardWebhookVerifier;
use Kinetis\Webhooks\Tests\Fixtures\Endpoints;
use Kinetis\Webhooks\Tests\Fixtures\EventLog;
use Kinetis\Webhooks\Tests\Fixtures\FailedJobs;
use Kinetis\Webhooks\Tests\Fixtures\InMemoryQueue;
use Kinetis\Webhooks\Tests\Fixtures\RecordingListener;
use Kinetis\Webhooks\Tests\Fixtures\RecordingLogger;
use Kinetis\Webhooks\Tests\Fixtures\StaticResolver;
use Kinetis\Webhooks\WebhookDelivery;
use Kinetis\Webhooks\WebhookEndpoint;
use Kinetis\Webhooks\WebhookEndpoints;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Each delivery runs through the real QueueWorker, so an outcome is the
 * settlement the backend sees: an ack, a release with its delay, or a
 * fail with a failed-job record.
 */
final class DeliverWebhookTest extends TestCase
{
    private Endpoints $endpoints;

    private EventLog $events;

    private RecordingLogger $logger;

    private FailedJobs $failedJobs;

    private InMemoryQueue $queue;

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

    /** @var list<MockResponse> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->endpoints = new Endpoints();
        $this->endpoints->endpoints['ep_1'] = new WebhookEndpoint('https://receiver.test/hooks?token=abc', [SignatureTest::SECRET]);
        $this->events = new EventLog();
        $this->logger = new RecordingLogger();
        $this->failedJobs = new FailedJobs();
        $this->queue = new InMemoryQueue();
    }

    private function worker(bool $allowPrivateNetworks = false): QueueWorker
    {
        $transport = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];

            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }

            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $options['body']];

            return array_shift($this->responses) ?? new MockResponse('', ['http_code' => 200]);
        });

        $guard = new GuardedSocketConnector($allowPrivateNetworks, new StaticResolver([
            'receiver.test' => ['93.184.215.14'],
            'internal.test' => ['93.184.215.14', '10.0.0.1'],
        ]));

        $registry = new EventListenerRegistry();
        $registry->register(RecordingListener::class);

        $app = new AppScope();
        $app->instance(WebhookEndpoints::class, $this->endpoints);
        $app->instance(WebhookDelivery::class, new WebhookDelivery($guard, 15.0, $transport));
        $app->instance(EventLog::class, $this->events);
        $app->instance(LoggerInterface::class, $this->logger);
        $app->instance(EventListenerRegistry::class, $registry);
        $app->boot();

        return new QueueWorker($app, $this->queue, failedJobs: $this->failedJobs);
    }

    private function push(int $maxAttempts = WebhookDelivery::MAX_ATTEMPTS, string $endpointId = 'ep_1'): DeliverWebhook
    {
        $job = DeliverWebhook::create($endpointId, 'invoice.paid', ['invoice' => 'in_1', 'amount' => 12.0, 'note' => 'café/€']);
        $this->queue->push($job, maxAttempts: $maxAttempts);

        return $job;
    }

    private function respond(int $status, array $headers = []): void
    {
        $this->responses[] = new MockResponse('', ['http_code' => $status, 'response_headers' => $headers]);
    }

    public function test_a_2xx_acks_and_reports_delivery_of_the_exact_signed_bytes(): void
    {
        $job = $this->push();
        $this->respond(202);

        $this->worker()->processNext();

        self::assertSame(1, $this->queue->acked);
        self::assertSame([], $this->queue->releaseDelays);
        self::assertEquals([new WebhookDelivered('ep_1', $job->messageId, 1, 202)], $this->events->events);

        [$request] = $this->requests;
        self::assertSame('POST', $request['method']);
        self::assertSame('https://receiver.test/hooks?token=abc', $request['url']);
        self::assertSame($job->body, $request['body'], 'the body is sent as stored, never re-encoded');
        self::assertSame('application/json', $request['headers']['content-type']);
        self::assertSame($job->messageId, $request['headers']['webhook-id']);
        self::assertEqualsWithDelta(time(), (int) $request['headers']['webhook-timestamp'], 5);

        // Recomputed independently of Signature.
        $key = base64_decode(substr(SignatureTest::SECRET, 6), true);
        self::assertSame(
            'v1,' . base64_encode(hash_hmac('sha256', "{$job->messageId}.{$request['headers']['webhook-timestamp']}.{$job->body}", (string) $key, true)),
            $request['headers']['webhook-signature'],
        );

        new StandardWebhookVerifier([SignatureTest::SECRET])->verify(
            new ServerRequest('POST', $request['url'], $request['headers'], $request['body']),
        );
    }

    public function test_every_attempt_sends_the_same_body_and_id_with_a_fresh_signature_per_secret(): void
    {
        $second = 'whsec_' . base64_encode(random_bytes(32));
        $this->endpoints->endpoints['ep_1'] = new WebhookEndpoint('https://receiver.test/hooks', [SignatureTest::SECRET, $second]);
        $this->push();
        $this->respond(500);
        $worker = $this->worker();

        $worker->processNext();
        $worker->processNext();

        self::assertCount(2, $this->requests);
        self::assertSame($this->requests[0]['body'], $this->requests[1]['body']);
        self::assertSame($this->requests[0]['headers']['webhook-id'], $this->requests[1]['headers']['webhook-id']);
        self::assertCount(2, explode(' ', $this->requests[1]['headers']['webhook-signature']));

        foreach ([[SignatureTest::SECRET], [$second]] as $secrets) {
            new StandardWebhookVerifier($secrets)->verify(new ServerRequest('POST', 'https://receiver.test/hooks', $this->requests[1]['headers'], $this->requests[1]['body']));
        }
    }

    public function test_a_deleted_endpoint_acks_with_nothing_sent_or_dispatched(): void
    {
        $this->push(endpointId: 'ep_deleted');

        $this->worker()->processNext();

        self::assertSame(1, $this->queue->acked);
        self::assertSame([], $this->requests);
        self::assertSame([], $this->events->events);
    }

    public function test_410_marks_the_endpoint_gone_and_acks_without_a_failed_job(): void
    {
        $job = $this->push();
        $this->respond(410);

        $this->worker()->processNext();

        self::assertSame(['ep_1'], $this->endpoints->gone);
        self::assertSame(1, $this->queue->acked);
        self::assertSame([], $this->failedJobs->records);
        self::assertEquals([new WebhookDeliveryFailed('ep_1', $job->messageId, 1, WebhookFailure::Gone, 410)], $this->events->events);
    }

    public function test_a_destination_with_an_internal_address_is_refused_and_acked_without_retry(): void
    {
        $this->endpoints->endpoints['ep_1'] = new WebhookEndpoint('https://internal.test/hooks', [SignatureTest::SECRET]);
        $job = $this->push();

        $this->worker()->processNext();

        self::assertSame([], $this->requests);
        self::assertSame(1, $this->queue->acked);
        self::assertSame([], $this->queue->releaseDelays);
        self::assertEquals([new WebhookDeliveryFailed('ep_1', $job->messageId, 1, WebhookFailure::Refused, null)], $this->events->events);
        self::assertStringContainsString('10.0.0.1', $this->logger->entries[0]['message']);
    }

    public function test_plain_http_is_refused_unless_private_networks_are_allowed(): void
    {
        $this->endpoints->endpoints['ep_1'] = new WebhookEndpoint('http://receiver.test/hooks', [SignatureTest::SECRET]);
        $this->push();
        $this->push();

        $this->worker()->processNext();
        self::assertSame([], $this->requests);
        self::assertSame(WebhookFailure::Refused, $this->events->events[0]->reason ?? null);

        $this->worker(allowPrivateNetworks: true)->processNext();
        self::assertCount(1, $this->requests);
    }

    public function test_a_delta_seconds_retry_after_on_503_sets_the_retry_delay(): void
    {
        $this->push();
        $this->respond(503, ['Retry-After: 7']);

        $this->worker()->processNext();

        self::assertSame([7], $this->queue->releaseDelays);
    }

    public function test_a_retry_after_beyond_the_queue_ceiling_is_held_at_it(): void
    {
        $this->push();
        $this->respond(429, ['Retry-After: 99999999999']);

        $this->worker()->processNext();

        self::assertSame([RetryLater::MAX_SECONDS], $this->queue->releaseDelays);
    }

    /**
     * The first schedule entry is 5 seconds, whose 10% jitter rounds to
     * nothing, so these delays are exact.
     */
    public function test_an_http_date_retry_after_or_one_on_another_status_falls_back_to_the_schedule(): void
    {
        $this->push();
        $this->push();
        $this->respond(503, ['Retry-After: Wed, 21 Oct 2026 07:28:00 GMT']);
        $this->respond(500, ['Retry-After: 7']);
        $worker = $this->worker();

        $worker->processNext();
        $worker->processNext();

        self::assertSame([5, 5], $this->queue->releaseDelays);
    }

    public function test_a_transport_failure_is_retried_on_the_schedule(): void
    {
        $this->push();
        $this->responses[] = new MockResponse('', ['error' => 'Operation timed out']);
        $this->responses[] = new MockResponse('', ['error' => 'Operation timed out']);
        $worker = $this->worker();

        $worker->processNext();
        $worker->processNext();

        self::assertSame(5, $this->queue->releaseDelays[0]);
        self::assertEqualsWithDelta(300, $this->queue->releaseDelays[1], 30);
        self::assertSame([], $this->events->events);
    }

    public function test_a_redirect_is_not_followed_and_is_retried(): void
    {
        $this->push();
        $this->respond(302, ['Location: https://elsewhere.test/']);

        $this->worker()->processNext();

        self::assertCount(1, $this->requests);
        self::assertSame([5], $this->queue->releaseDelays);
    }

    public function test_the_last_failed_attempt_reports_exhaustion_and_records_a_failed_job(): void
    {
        $job = $this->push(maxAttempts: 2);
        $this->respond(500);
        $this->respond(503);
        $worker = $this->worker();

        $worker->processNext();
        $worker->processNext();

        self::assertCount(1, $this->queue->releaseDelays);
        self::assertSame(1, $this->queue->failed);
        self::assertCount(1, $this->failedJobs->records);
        self::assertSame(RetryLater::class, $this->failedJobs->records[0]->exceptionClass);
        self::assertStringContainsString('was answered 503', $this->failedJobs->records[0]->exceptionMessage);
        self::assertEquals([new WebhookDeliveryFailed('ep_1', $job->messageId, 2, WebhookFailure::Exhausted, 503)], $this->events->events);
    }

    public function test_no_secret_reaches_the_stored_job_the_logs_or_the_failed_job_record(): void
    {
        $this->push(maxAttempts: 2);
        $this->respond(500);
        $this->responses[] = new MockResponse('', ['error' => 'Operation timed out']);
        $worker = $this->worker();

        $worker->processNext();
        $worker->processNext();

        $logged = '';

        foreach ($this->logger->entries as $entry) {
            $logged .= $entry['message'] . json_encode($entry['context']['job'] ?? null);

            for ($e = $entry['context']['exception'] ?? null; $e !== null; $e = $e->getPrevious()) {
                $logged .= $e->getMessage() . $e->getTraceAsString();
            }
        }

        $key = (string) base64_decode(substr(SignatureTest::SECRET, 6), true);

        self::assertCount(1, $this->failedJobs->records);
        self::assertNotSame('', $logged);

        foreach (['stored job' => serialize($this->queue->stored), 'logs' => $logged, 'failed job' => serialize($this->failedJobs->records)] as $where => $haystack) {
            self::assertStringNotContainsString(substr(SignatureTest::SECRET, 6), $haystack, "the secret reached the {$where}");
            self::assertStringNotContainsString($key, $haystack, "the key bytes reached the {$where}");
        }
    }

    public function test_a_throwing_listener_does_not_turn_a_delivery_into_a_retry(): void
    {
        $this->push();
        $this->events->throw = true;

        $this->worker()->processNext();

        self::assertSame(1, $this->queue->acked);
        self::assertCount(1, $this->requests);
        self::assertStringContainsString('listener failed', $this->logger->entries[0]['message']);
    }

    public function test_create_builds_a_standard_payload_and_a_fresh_message_id(): void
    {
        $first = DeliverWebhook::create('ep_1', 'invoice.paid', ['id' => 'in_1']);
        $second = DeliverWebhook::create('ep_1', 'invoice.paid', []);

        self::assertMatchesRegularExpression('/^msg_[a-z2-7]{26}$/D', $first->messageId);
        self::assertNotSame($first->messageId, $second->messageId);

        $payload = json_decode($first->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['type', 'timestamp', 'data'], array_keys($payload));
        self::assertSame('invoice.paid', $payload['type']);
        self::assertSame(['id' => 'in_1'], $payload['data']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', $payload['timestamp']);
        self::assertStringContainsString('"data":{}', $second->body);
    }

    public function test_the_retry_schedule_stays_within_ten_percent_and_the_queue_ceiling(): void
    {
        foreach (range(1, 12) as $attempt) {
            $base = WebhookDelivery::SCHEDULE_SECONDS[min($attempt, 8) - 1];
            $delay = WebhookDelivery::retryDelaySeconds($attempt);

            self::assertGreaterThanOrEqual($base - intdiv($base, 10), $delay);
            self::assertLessThanOrEqual(min($base + intdiv($base, 10), RetryLater::MAX_SECONDS), $delay);
        }

        self::assertSame(WebhookDelivery::MAX_ATTEMPTS, \count(WebhookDelivery::SCHEDULE_SECONDS) + 1);
    }
}
