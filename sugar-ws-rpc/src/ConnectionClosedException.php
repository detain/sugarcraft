<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * The connection is gone (or is going) and cannot carry the call.
 *
 * Outstanding requests are rejected with this exception when the transport
 * closes, when close() is called while calls are in flight, and when a send
 * races a teardown. It names the close code and reason so callers can tell
 * the difference between a polite goodbye and an abrupt socket death without
 * reading transport internals.
 */
final class ConnectionClosedException extends \RuntimeException
{
    public function __construct(
        string $message = 'The WebSocket connection is closed',
        public readonly int $closeCode = 1006,
        public readonly string $closeReason = '',
        public readonly bool $wasClean = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
