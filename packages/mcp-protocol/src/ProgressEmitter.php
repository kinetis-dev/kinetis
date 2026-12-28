<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

use Closure;
use Kinetis\McpProtocol\Exception\RequestCancelledException;

/**
 * Emits `notifications/progress` for one `tools/call`, tied to the
 * progress token that call carried, and tells the tool whether the client
 * has cancelled the call.
 *
 * report() calls the transport's emit closure inline, on the tool's own
 * call stack, and returns when it returns; how long that takes is the
 * transport's to decide. A call that carried no token, or a
 * transport that cannot carry a notification, leaves $emit null and every
 * report() is a no-op, so tool code can always call it without asking
 * which context it is in.
 *
 * Cancellation is cooperative. $cancelled is the transport's own
 * observation, and only a transport that can observe a cancelled call
 * supplies one; without it isCancelled() is always false. Once it reports
 * true, report() throws {@see RequestCancelledException} instead of
 * emitting, so a tool that reports progress stops at its next report, and
 * a tool that reports nothing can ask isCancelled() itself.
 *
 * `total` and `message` are omitted from the notification when not given
 * rather than written as null: an absent optional and an explicit null
 * are different values, and only the first is what "not reported" means.
 */
final readonly class ProgressEmitter
{
    /**
     * @param Closure(array<string, mixed>): void|null $emit receives one
     *        complete JSON-RPC notification message to send
     * @param Closure(): bool|null $cancelled true once the transport has
     *        observed that the client cancelled this call
     */
    public function __construct(
        private ?Closure $emit = null,
        private int|string|null $token = null,
        private ?Closure $cancelled = null,
    ) {}

    public function isCancelled(): bool
    {
        return $this->cancelled !== null && ($this->cancelled)();
    }

    /**
     * @throws RequestCancelledException once the client has cancelled the call
     */
    public function report(int|float $progress, int|float|null $total = null, ?string $message = null): void
    {
        if ($this->isCancelled()) {
            throw new RequestCancelledException();
        }

        if ($this->emit === null) {
            return;
        }

        $params = ['progressToken' => $this->token, 'progress' => $progress];

        if ($total !== null) {
            $params['total'] = $total;
        }

        if ($message !== null) {
            $params['message'] = $message;
        }

        ($this->emit)(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => $params]);
    }
}
