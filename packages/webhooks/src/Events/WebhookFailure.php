<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Events;

enum WebhookFailure: string
{
    /** The endpoint answered 410 Gone; WebhookEndpoints::gone() was called. */
    case Gone = 'gone';

    /** The SSRF guard refused the URL scheme or a resolved address. */
    case Refused = 'refused';

    /** The last attempt failed; the queue records the job as failed. */
    case Exhausted = 'exhausted';
}
