<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Async\CancellationSource;

/**
 * What the `always` stages of a cancelled run may still take: one span of time
 * for all of them together, those of included workflows too, which whoever
 * cancelled can cut short by cancelling again.
 */
final class ClosingTime
{
    /** Cancelled when the time is up or {@see end()} was called. */
    public readonly CancellationSource $cancellation;

    private readonly int $until;

    private bool $ranOut = false;

    /** @param \Closure(): int $clock nanoseconds that only go up */
    public function __construct(private readonly \Closure $clock, private readonly int $seconds)
    {
        $this->cancellation = CancellationSource::new();
        $this->until = $clock() + $seconds * 1_000_000_000;
    }

    public function secondsLeft(): float
    {
        return $this->cancellation->isCancelled() ? 0.0 : max(0.0, ($this->until - ($this->clock)()) / 1_000_000_000);
    }

    public function isOver(): bool
    {
        if (!$this->cancellation->isCancelled() && $this->secondsLeft() <= 0.0) {
            $this->ranOut = true;
            $this->cancellation->cancel();
        }

        return $this->cancellation->isCancelled();
    }

    public function end(): void
    {
        $this->cancellation->cancel();
    }

    /** Why a stage that was running when it was over has no result; null when the user ended it. */
    public function reason(): ?string
    {
        return $this->ranOut ? "stopped: after a cancel the closing stages have {$this->seconds} seconds, all together" : null;
    }
}
