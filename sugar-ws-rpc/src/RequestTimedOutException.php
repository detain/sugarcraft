<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc;

/**
 * A request outlived the ClientOptions request timeout.
 *
 * The timeout is opt-in (the timeout ban: no blanket wall-clock on user-paced work);
 * when it is armed and fires, the call is failed locally with this exception
 * and — if a cancel method is configured — a cancel notification rides the
 * wire so the server can stop work it will never be asked to deliver.
 */
final class RequestTimedOutException extends \RuntimeException
{
    public function __construct(
        public readonly int|string $requestId,
        public readonly float $timeoutSeconds,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Request %s exceeded its %.3fs timeout', (string) $requestId, $timeoutSeconds),
            0,
            $previous,
        );
    }
}
