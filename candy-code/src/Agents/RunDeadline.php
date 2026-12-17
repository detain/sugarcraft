<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Support\RunTimedOut;

/**
 * A delegated run's own wall-clock bound, checked cooperatively.
 *
 * A run held in the calling process cannot be killed from outside it without
 * killing the turn, so it stops itself: {@see check()} is called at the same
 * progress points a cancellation is (a tool about to start, a provider step
 * about to go out) and throws {@see RunTimedOut} once the bound has passed.
 * A single blocking provider call or tool runs to its own bound first; the
 * run stops at the next progress point after the deadline. The run's failure
 * boundary turns that throw into a timed-out, resumable result.
 *
 * Shared by `Task`'s engine path and {@see EngineExecutor}, so both doors
 * time out the same way. No bound ({@see none()}) never throws: an agent
 * carries no default timeout ({@see AgentLimits}).
 */
final class RunDeadline
{
    /** @param \Closure(): float $clock seconds, monotonic enough for one run */
    private function __construct(
        public readonly ?int $seconds,
        private readonly ?float $at,
        private readonly \Closure $clock,
    ) {
    }

    /**
     * A deadline $seconds from now on $clock (default `microtime(true)`);
     * null or a non-positive bound is none.
     *
     * @param ?\Closure(): float $clock
     */
    public static function after(?int $seconds, ?\Closure $clock = null): self
    {
        $clock ??= static fn (): float => microtime(true);
        if ($seconds === null || $seconds <= 0) {
            return new self(null, null, $clock);
        }

        return new self($seconds, $clock() + $seconds, $clock);
    }

    public static function none(): self
    {
        return self::after(null);
    }

    public function bounded(): bool
    {
        return $this->at !== null;
    }

    public function expired(): bool
    {
        return $this->at !== null && ($this->clock)() >= $this->at;
    }

    /** @throws RunTimedOut once the bound has passed */
    public function check(): void
    {
        if ($this->expired()) {
            throw new RunTimedOut((int) $this->seconds);
        }
    }
}
