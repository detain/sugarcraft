<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * Which failed outbound calls may be sent again, and how long to wait.
 *
 * The question is never "is this error transient?" but "can replaying it apply
 * the same activity twice?". A 429 or 503 is the server turning the request away
 * before it acted, so replaying is safe for any method. A 5xx or a dropped
 * connection can arrive after the server already acted: only an idempotent
 * method (GET, PUT, DELETE) may be replayed on those, because a POST replayed
 * there could post the same message twice. Every other status is terminal.
 */
final class RetryPolicy
{
    public const BACKOFF_BASE_SECONDS = 0.25;

    public const BACKOFF_CAP_SECONDS = 10.0;

    /** @var list<string> */
    private const IDEMPOTENT_METHODS = ['GET', 'PUT', 'DELETE', 'HEAD'];

    /** A status the server sent before acting on the request. Null means no response arrived. */
    public static function replaySafe(string $method, ?int $status): bool
    {
        if ($status === 429 || $status === 503) {
            return true;
        }
        if ($status !== null && $status !== 500 && $status !== 502 && $status !== 504) {
            return false;
        }

        // The outcome is unknown (no response, or a 5xx that may have applied).
        return \in_array(\strtoupper($method), self::IDEMPOTENT_METHODS, true);
    }

    /**
     * Exponential wait for the retry after the given attempt: 0.25s, 0.5s, 1s,
     * doubling, capped at 10s. Attempt 0 is the first retry.
     */
    public static function backoffSeconds(int $attempt): float
    {
        return \min(self::BACKOFF_CAP_SECONDS, self::BACKOFF_BASE_SECONDS * (2 ** \max(0, $attempt)));
    }
}
