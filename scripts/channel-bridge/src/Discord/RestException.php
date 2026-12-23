<?php

declare(strict_types=1);

namespace ChannelBridge\Discord;

use SugarCraft\Plugins\Bridge\RetryLater;

/**
 * A Discord REST failure: the HTTP status (0 when the request never
 * completed) and the message the operator needs in the log.
 */
class RestException extends \RuntimeException implements RetryLater
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly float $retryAfter = 0.0,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function retryAfter(): float
    {
        return $this->retryAfter;
    }
}
