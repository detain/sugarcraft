<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Clock;

use SugarCraft\Testing\Lang;

/**
 * A deterministic, advance-on-demand time source for simulated programs.
 *
 * {@see \SugarCraft\Testing\LoopPin} pins the REAL loop's clock so bounded
 * waits behave under ext-uv; it cannot answer "what happens after ten
 * seconds", only "what happens after ten real seconds". This clock closes
 * that gap: virtual time moves ONLY when a test (or the simulator's tick
 * drain) asks it to, so frame cadences and animation delays complete in
 * zero wall time and two identical scripts observe identical timelines.
 * That makes it the harness-side enabler of the no-wall-clock-timeout law
 * (E646): a slow-animation test armed with this clock never races the CI
 * scheduler, because there is no scheduler to race.
 *
 * Mutability is deliberate: a clock that only moves on explicit
 * {@see advance()} is an instrument, not a value. Every mutation is a
 * NAMED verb (advance/advanceTo), never a `with*()` — the immutability law
 * binds value objects; here the dated exemption is the whole design (the
 * simulator holds the reference and jumps it forward as ticks fall due).
 *
 * Forward-only by construction: backward jumps would make dueAt comparisons
 * in the tick drain meaningless, so they are refused by name instead of
 * silently rewinding a timeline a model already reacted to.
 *
 * First-party design (no upstream: charmbracelet/teatest simulates with
 * real timers) — see docs/MATCHUPS.md.
 */
final class VirtualClock
{
    private function __construct(
        private float $seconds,
    ) {}

    /**
     * Factory — start at an instant (default: zero).
     *
     * The start may be negative (a timeline may legitimately begin below
     * zero; only forward motion from there is required), but it must be
     * finite — a NAN start would poison every dueAt comparison.
     */
    public static function new(float $startSeconds = 0.0): self
    {
        if (!is_finite($startSeconds)) {
            throw new \RuntimeException(Lang::t('clock.start_invalid', ['seconds' => self::spell($startSeconds)]));
        }

        return new self($startSeconds);
    }

    /** The current virtual instant, in seconds. */
    public function now(): float
    {
        return $this->seconds;
    }

    /**
     * Move virtual time forward by a non-negative amount.
     *
     * @throws \RuntimeException on a non-finite or negative delta
     */
    public function advance(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0.0) {
            throw new \RuntimeException(Lang::t('clock.advance_invalid', ['seconds' => self::spell($seconds)]));
        }

        $this->seconds += $seconds;
    }

    /**
     * Jump virtual time to an exact instant, forward only.
     *
     * The simulator's tick drain uses this rather than advanceTo(now()+d)
     * arithmetic so the landed instant is bit-exact: dueAt comparisons after
     * the jump must see the scheduled time itself, not a float-summed
     * approximation of it.
     *
     * @throws \RuntimeException on a non-finite instant or a backward jump
     */
    public function advanceTo(float $instant): void
    {
        if (!is_finite($instant)) {
            throw new \RuntimeException(Lang::t('clock.advance_invalid', ['seconds' => self::spell($instant)]));
        }

        if ($instant < $this->seconds) {
            throw new \RuntimeException(Lang::t('clock.advance_to_past', [
                'now'       => self::spell($this->seconds),
                'requested' => self::spell($instant),
            ]));
        }

        $this->seconds = $instant;
    }

    /** Spell a rejected float for the message without locale surprises. */
    private static function spell(float $value): string
    {
        if (is_nan($value)) {
            return 'NAN';
        }
        if ($value === INF) {
            return 'INF';
        }
        if ($value === -INF) {
            return '-INF';
        }

        return var_export($value, true);
    }
}
