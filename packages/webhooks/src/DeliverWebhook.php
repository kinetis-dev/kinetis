<?php

declare(strict_types=1);

namespace Kinetis\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use Kinetis\Events\EventDispatcher;
use Kinetis\Queue\Attributes\Sensitive;
use Kinetis\Queue\Exception\RetryLater;
use Kinetis\Queue\Job;
use Kinetis\Queue\JobAttempt;
use Kinetis\RevoltHttpClient\Exception\HttpRequestException;
use Kinetis\Webhooks\Events\WebhookDelivered;
use Kinetis\Webhooks\Events\WebhookDeliveryFailed;
use Kinetis\Webhooks\Events\WebhookFailure;
use Kinetis\Webhooks\Exception\DeniedDestination;
use Amp\Socket\ConnectException;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * Delivers one webhook to one endpoint, one attempt per queue delivery.
 * Push it with WebhookDelivery::MAX_ATTEMPTS:
 *
 *     $queue->push(DeliverWebhook::create($endpointId, 'invoice.paid', $data), maxAttempts: WebhookDelivery::MAX_ATTEMPTS);
 *
 * The job carries the endpoint's ID, never its URL or secrets: both are
 * read through WebhookEndpoints at every attempt. $body is the exact
 * JSON every attempt sends and signs; it is #[Sensitive] so a job given
 * up on does not log the event data.
 *
 * Outcomes, per attempt:
 * - endpoint not found: dropped, nothing dispatched;
 * - 2xx: WebhookDelivered;
 * - 410 Gone: WebhookEndpoints::gone(), then WebhookDeliveryFailed (Gone);
 * - the SSRF guard refuses the URL: WebhookDeliveryFailed (Refused);
 * - 429, 502, 503 or 504 with a delta-seconds Retry-After: retried after
 *   that many seconds, at most RetryLater::MAX_SECONDS;
 * - any other status, a timeout, or a connection failure: retried on
 *   WebhookDelivery::SCHEDULE_SECONDS;
 * - a failure on the last attempt: WebhookDeliveryFailed (Exhausted), and
 *   the queue fails the job as usual.
 *
 * The first three return, so the queue acks; a retry is a RetryLater
 * throw. A listener that throws is logged and does not change the
 * outcome, so a delivered webhook is never sent again because of it.
 */
final readonly class DeliverWebhook implements Job
{
    private const array RETRY_AFTER_STATUSES = [429, 502, 503, 504];

    private const string ID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    public function __construct(
        public string $endpointId,
        public string $messageId,
        #[Sensitive]
        public string $body,
    ) {}

    /**
     * A new webhook: a fresh `msg_` ID (26 base32 characters of random
     * data) and the body `{"type", "timestamp", "data"}`, encoded once
     * here. $timestamp is when the event occurred, ISO 8601 in UTC.
     *
     * @param array<array-key, mixed> $data
     */
    public static function create(string $endpointId, string $type, array $data): self
    {
        $body = json_encode(
            [
                'type' => $type,
                'timestamp' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'data' => $data === [] ? new stdClass() : $data,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return new self($endpointId, self::newMessageId(), $body);
    }

    public function handle(
        WebhookEndpoints $endpoints,
        WebhookDelivery $delivery,
        JobAttempt $attempt,
        EventDispatcher $events,
        LoggerInterface $logger,
    ): void {
        $endpoint = $endpoints->find($this->endpointId);

        if ($endpoint === null) {
            return;
        }

        try {
            ['status' => $status, 'retryAfter' => $retryAfter] = $delivery->send($endpoint, $this->messageId, $this->body);
        } catch (DeniedDestination $refused) {
            $logger->warning("Webhook {$this->messageId} to endpoint {$this->endpointId} was refused: {$refused->getMessage()}");
            $this->dispatch($events, $logger, new WebhookDeliveryFailed($this->endpointId, $this->messageId, $attempt->number, WebhookFailure::Refused, null));

            return;
        } catch (ConnectException|HttpRequestException $e) {
            $this->retry($attempt, $events, $logger, null, WebhookDelivery::retryDelaySeconds($attempt->number), $e);
        }

        if ($status >= 200 && $status < 300) {
            $this->dispatch($events, $logger, new WebhookDelivered($this->endpointId, $this->messageId, $attempt->number, $status));

            return;
        }

        if ($status === 410) {
            $endpoints->gone($this->endpointId);
            $this->dispatch($events, $logger, new WebhookDeliveryFailed($this->endpointId, $this->messageId, $attempt->number, WebhookFailure::Gone, 410));

            return;
        }

        $delay = \in_array($status, self::RETRY_AFTER_STATUSES, true) && $retryAfter !== null && preg_match('/^\d+$/D', trim($retryAfter)) === 1
            ? min((int) trim($retryAfter), RetryLater::MAX_SECONDS)
            : WebhookDelivery::retryDelaySeconds($attempt->number);

        $this->retry($attempt, $events, $logger, $status, $delay, null);
    }

    /**
     * On the last attempt, reports the delivery as failed before the
     * throw that has the queue fail the job.
     */
    private function retry(JobAttempt $attempt, EventDispatcher $events, LoggerInterface $logger, ?int $status, int $delay, ?Throwable $cause): never
    {
        if ($attempt->last) {
            $this->dispatch($events, $logger, new WebhookDeliveryFailed($this->endpointId, $this->messageId, $attempt->number, WebhookFailure::Exhausted, $status));
        }

        throw new RetryLater(
            $delay,
            $status !== null
                ? "Webhook {$this->messageId} to endpoint {$this->endpointId} was answered {$status}."
                : "Webhook {$this->messageId} to endpoint {$this->endpointId} got no response: {$cause?->getMessage()}",
            $cause,
        );
    }

    private function dispatch(EventDispatcher $events, LoggerInterface $logger, object $event): void
    {
        try {
            $events->dispatch($event);
        } catch (Throwable $e) {
            $logger->error('A ' . $event::class . " listener failed for webhook {$this->messageId}: {$e->getMessage()}", ['exception' => $e]);
        }
    }

    private static function newMessageId(): string
    {
        $bits = '';

        foreach (str_split(random_bytes(17)) as $byte) {
            $bits .= str_pad(decbin(\ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $id = 'msg_';

        for ($i = 0; $i < 26 * 5; $i += 5) {
            $id .= self::ID_ALPHABET[(int) bindec(substr($bits, $i, 5))];
        }

        return $id;
    }
}
