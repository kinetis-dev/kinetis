<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Exception;

use RuntimeException;

/**
 * An inbound request failed Standard Webhooks verification: a header
 * missing or malformed, a timestamp outside the tolerance, or no v1
 * signature matching any secret. The message names which, never a secret.
 */
final class InvalidWebhookSignature extends RuntimeException
{
}
