<?php

declare(strict_types=1);

namespace Kinetis\Http\Exception;

use RuntimeException;

/**
 * A PSR-7 stream operation the stream cannot perform: one it does not
 * support, a position outside it, or any use after it was detached. A
 * `RuntimeException`, as `StreamInterface` documents for these failures.
 */
final class StreamException extends RuntimeException {}
