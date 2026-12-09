<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * Typed retry budget with a declared backoff curve — the one shape for "try
 * again" in this lib, so no transport leg invents its own sleep loop.
 *
 * The policy is a pure value object plus two small effects: {@see delayFor()}
 * answers the wait (seconds) after a completed attempt with no clock and no
 * sleep, and {@see sleepAfter()} spends it through the sleeper seam. The
 * default sleeper is a bounded `usleep`; a suite (or a caller that wants the
 * decision logged but not spent) swaps it via {@see withSleeper()} and reads
 * back exactly what the curve prescribed.
 *
 * The curve, for completed attempt `a` (1-based), with base `b` and ceiling
 * `M`:
 *
 *  - constant:    min(b, M)
 *  - linear:      min(b * a, M)
 *  - exponential: min(b * 2^(a-1), M)
 *
 * Attempt numbers above the curve never wrap and never overflow: the ceiling
 * applies to every shape, and non-positive or absurd `a` floors at the base.
 *
 * {@see run()} is the executor: it calls the operation, consults
 * `$isRetryable` (default: any {@see \GuzzleHttp\Exception\TransferException}
 * is retryable), sleeps per the curve, and re-issues — up to `attempts` calls
 * total. A terminal failure rethrows the last Throwable, never a silent
 * null. {@see retryableStatus()} is the companion rule for HTTP answers a
 * transport did not fail on: 429 (rate limited) and 5xx (server trouble) are
 * transient; everything else under 400, and every 4xx but 429, is final.
 */
final class RetryPolicy
{
    public const BACKOFF_CONSTANT = 'constant';

    public const BACKOFF_LINEAR = 'linear';

    public const BACKOFF_EXPONENTIAL = 'exponential';

    public readonly string $backoff;

    public readonly int $attempts;

    public readonly float $baseDelaySeconds;

    public readonly float $maximumDelaySeconds;

    /** @var \Closure(float): void */
    private \Closure $sleeper;

    /**
     * @param int   $attempts           total calls allowed, including the first (>= 1)
     * @param float $baseDelaySeconds   the a=1 delay, and the constant-curve delay (>= 0)
     * @param float $maximumDelaySeconds ceiling every curve respects (>= 0)
     */
    private function __construct(
        string $backoff,
        int $attempts,
        float $baseDelaySeconds,
        float $maximumDelaySeconds,
        ?\Closure $sleeper,
    ) {
        if ($backoff !== self::BACKOFF_CONSTANT && $backoff !== self::BACKOFF_LINEAR && $backoff !== self::BACKOFF_EXPONENTIAL) {
            throw new \InvalidArgumentException('unknown backoff: ' . $backoff);
        }
        if ($attempts < 1) {
            throw new \InvalidArgumentException('attempts must be at least 1, got: ' . $attempts);
        }
        if ($baseDelaySeconds < 0 || !\is_finite($baseDelaySeconds)) {
            throw new \InvalidArgumentException('base delay must be a finite non-negative number of seconds');
        }
        if ($maximumDelaySeconds < 0 || !\is_finite($maximumDelaySeconds)) {
            throw new \InvalidArgumentException('maximum delay must be a finite non-negative number of seconds');
        }
        $this->backoff = $backoff;
        $this->attempts = $attempts;
        $this->baseDelaySeconds = $baseDelaySeconds;
        $this->maximumDelaySeconds = $maximumDelaySeconds;
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                \usleep((int) \round($seconds * 1000000));
            }
        };
    }

    /** The plain-curve starting point: three calls, exponential backoff from a second, capped at half a minute. */
    public static function new(string $backoff = self::BACKOFF_EXPONENTIAL): self
    {
        return new self($backoff, 3, 1.0, 30.0, null);
    }

    /** A policy that grants exactly one call — the never-retry shape callers pass to mean "off". */
    public static function none(): self
    {
        return new self(self::BACKOFF_CONSTANT, 1, 0.0, 0.0, null);
    }

    public function withBackoff(string $backoff): self
    {
        return new self($backoff, $this->attempts, $this->baseDelaySeconds, $this->maximumDelaySeconds, $this->sleeper);
    }

    public function withAttempts(int $attempts): self
    {
        return new self($this->backoff, $attempts, $this->baseDelaySeconds, $this->maximumDelaySeconds, $this->sleeper);
    }

    public function withBaseDelaySeconds(float $seconds): self
    {
        return new self($this->backoff, $this->attempts, $seconds, $this->maximumDelaySeconds, $this->sleeper);
    }

    public function withMaximumDelaySeconds(float $seconds): self
    {
        return new self($this->backoff, $this->attempts, $this->baseDelaySeconds, $seconds, $this->sleeper);
    }

    /**
     * Replace the effect that spends the delay (`fn (float $seconds): void`).
     * The curve decides the wait; the sleeper only feels it.
     */
    public function withSleeper(\Closure $sleeper): self
    {
        return new self($this->backoff, $this->attempts, $this->baseDelaySeconds, $this->maximumDelaySeconds, $sleeper);
    }

    /** Seconds the policy prescribes after `$completedAttempt` (1-based), respecting the ceiling. */
    public function delayFor(int $completedAttempt): float
    {
        $a = max(1, $completedAttempt);
        $raw = match ($this->backoff) {
            self::BACKOFF_CONSTANT => $this->baseDelaySeconds,
            self::BACKOFF_LINEAR => $this->baseDelaySeconds * $a,
            default => $this->baseDelaySeconds * (2 ** ($a - 1)),
        };

        return \min($raw, $this->maximumDelaySeconds);
    }

    /** Spend the prescribed wait (through the sleeper seam) after a completed attempt. */
    public function sleepAfter(int $completedAttempt): void
    {
        ($this->sleeper)($this->delayFor($completedAttempt));
    }

    /**
     * Is this HTTP status worth another request? 429 says "come back later"
     * and 5xx says the server itself tripped; every other answer is final.
     */
    public static function retryableStatus(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    /**
     * Run `$operation` under this budget. `$isRetryable` decides whether a
     * thrown Throwable may be retried (default: transfer failures may,
     * anything else is terminal — the rule callers with typed failure
     * classes can widen). `$onRetry`, when given, is told
     * `(Throwable $failure, int $completedAttempt)` before each sleep. The
     * operation's value comes back on success; the LAST failure rethrows
     * when the budget dies.
     *
     * @param callable(): mixed                          $operation
     * @param (callable(\Throwable): bool)|null          $isRetryable
     * @param (callable(\Throwable, int): void)|null     $onRetry
     */
    public function run(callable $operation, ?callable $isRetryable = null, ?callable $onRetry = null): mixed
    {
        $isRetryable ??= static fn (\Throwable $t): bool => $t instanceof \GuzzleHttp\Exception\TransferException;
        $last = null;
        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            try {
                return $operation();
            } catch (\Throwable $t) {
                $last = $t;
                if ($attempt >= $this->attempts || !$isRetryable($t)) {
                    throw $t;
                }
                if ($onRetry !== null) {
                    $onRetry($t, $attempt);
                }
                $this->sleepAfter($attempt);
            }
        }
        // Unreachable: the loop returns or throws on every path. Fail loud if
        // a future edit ever opens one (no silent nulls in this lib).
        throw $last ?? new \LogicException('retry budget exhausted without a failure');
    }
}
