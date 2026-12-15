<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * Per-source token bucket for the webhook door. The check runs BEFORE the
 * bearer is parsed, so a flood of unauthenticated POSTs costs a map lookup
 * and never a JWKS dial. A bucket is a float token count refilled at a
 * steady rate, capped at its capacity; past a size bound the map sheds its
 * first-seen buckets one at a time, so a spray of spoofed sources can neither
 * grow it without limit nor refund the budgets already inside. Wiping the map
 * outright un-throttled every legitimate peer at once (candy-msteams-005);
 * eviction keeps a mid-list denial denied under the same flood.
 * The bucket key is opaque to the limiter and wholly caller-supplied — the
 * webhook door passes the peer's `REMOTE_ADDR` server param — this class
 * derives no identity, parses no address, and reads no header of its own.
 */
final class RateLimiter
{
    private const MAX_BUCKETS = 4096;

    /** @var array<string, array{tokens: float, at: float}> */
    private array $buckets = [];

    public function __construct(
        private readonly float $capacity = 30.0,
        private readonly float $refillPerSecond = 0.5,
    ) {
    }

    public function take(string $key, ?float $now = null): bool
    {
        $now ??= \microtime(true);
        // PHP arrays keep insertion order and a re-assignment holds its slot,
        // so the front of the map is the first-seen bucket: shedding it via
        // array_key_first() is O(1), bounding the map without refunding every
        // retained peer the way a whole-map wipe did.
        while (!isset($this->buckets[$key]) && \count($this->buckets) >= self::MAX_BUCKETS) {
            unset($this->buckets[\array_key_first($this->buckets)]);
        }
        $bucket = $this->buckets[$key] ?? ['tokens' => $this->capacity, 'at' => $now];
        $tokens = \min($this->capacity, $bucket['tokens'] + \max(0.0, $now - $bucket['at']) * $this->refillPerSecond);
        $allowed = $tokens >= 1.0;
        $this->buckets[$key] = ['tokens' => $allowed ? $tokens - 1.0 : $tokens, 'at' => $now];

        return $allowed;
    }
}
