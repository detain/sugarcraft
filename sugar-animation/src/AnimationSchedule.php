<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * The public delay table of a frame stream — sa-S09 (sugar-animation-018).
 *
 * Player drives playback from an absolute prefix-sum schedule, but until
 * now every number in that schedule was locked behind
 * `Player::update(TickMsg)`: a clock-driven host could not ask "which
 * frame is on screen at t?" and sugar-dashboard's AnimationPresenter
 * rebuilt a parallel engine (its own delay-0 fallback, its own cycle sum,
 * its own lookup) — destined to drift the moment the lib moved a delay
 * semantic. This VO is the one place those semantics live: `Player`
 * consumes it internally (its `cumulative()`/`framePeriod()` are reads of
 * this table, and PlayerScheduleTest pins the VO against Player's historic
 * outputs frame for frame), and any host with a `list<Frame>` can mint the
 * same schedule and read it without a Model in the loop.
 *
 * The schedule is a pure function of (frames, fixedFps): it carries no
 * clock, arms nothing and stops nothing — lap bounds and re-anchoring
 * stay the Player's playback policy, finite-loop cut-offs stay the
 * presenter's. `frameAt()` answers positions modulo one cycle forever;
 * a host with a playthrough bound checks the position before asking.
 *
 * Signature decisions (sa-S09, "signature decision in-commit"):
 *  - `fromFrames(list<Frame>, ?float $fixedFps = null)` carries the E-09
 *    uniform cadence as an input because Player's table folds it in; the
 *    cadence is validated at the Player door, so the VO trusts the value
 *    it is handed (null = follow the GIF delays).
 *  - `frameAt(float $seconds): int` — the seat's `float|int` resolves to a
 *    bare `float` parameter: PHP widens int arguments natively, so a
 *    `float|int` union would be decoration. The return is the frame INDEX;
 *    hosts holding the frame list index it themselves (the presenter's
 *    `frameAt(): ?Frame` is that one-line wrapper).
 *
 * Immutable value object: mint once per (frames, fixedFps) identity and
 * read it as often as the clock ticks.
 *
 * Mirrors nothing upstream — original SugarCraft work (2026-12-21).
 */
final class AnimationSchedule
{
    /**
     * The delay a zero-delay frame carries in the schedule, in
     * centiseconds — the lib's ONE delay-0 policy (sa-S09,
     * sugar-animation-018). {@see Frame} documents `delay 0` as "no delay
     * specified" (the GIF Graphic Control Extension's inherit-the-previous
     * marker), so a host may legitimately hand us 0 — and a 0-second slot
     * is a busy-loop flood, not playback. The schedule reads the marker as
     * this floor: every frame keeps a real slot. This is the same value
     * Player's MIN_TICK_CS floor used to apply at the table, so migrating
     * here moved the semantics without moving a byte of Player's
     * painted/quit timing; sugar-dashboard's presenter retired its parallel
     * `DEFAULT_DELAY_CS = 10` in the same landing. Rejected alternative:
     * chicle's fixed 50 ms rewrite of every zero
     * (tools/chafa/chicle-gif-loader.c:228-231) — it would fight the
     * Decoder's spec-honest inherit-previous policy.
     */
    public const DEFAULT_DELAY_CS = 1;

    /**
     * Prefix sums C[0..n] of the frame periods; C[n] is one full cycle.
     * The same list Player's `cumulative()` reads.
     *
     * @var list<float>
     */
    private readonly array $cumulative;

    /**
     * @param list<Frame> $frames
     */
    private function __construct(
        public readonly array $frames,
        public readonly ?float $fixedFps = null,
    ) {
        self::$builds++;

        // The one O(n) pass, spelled with Player's historic build order so
        // every arrival instant round-trips bit-for-bit.
        $c = [0.0];
        $n = count($this->frames);
        for ($i = 0; $i < $n; $i++) {
            $c[] = $c[$i] + $this->periodAt($i);
        }
        $this->cumulative = $c;
    }

    /**
     * @param list<Frame> $frames
     * @param ?float $fixedFps E-09 uniform cadence in frames per second;
     *        null = follow the GIF delays.
     */
    public static function fromFrames(array $frames, ?float $fixedFps = null): self
    {
        return new self($frames, $fixedFps);
    }

    /**
     * @return list<float>
     */
    public function cumulative(): array
    {
        return $this->cumulative;
    }

    public function frameCount(): int
    {
        return count($this->frames);
    }

    /**
     * One full playthrough, seconds — C[n].
     */
    public function cycleSeconds(): float
    {
        return $this->cumulative[count($this->frames)];
    }

    /**
     * Period (seconds) the frame at $index is scheduled to hold: uniform
     * 1/fps under the E-09 fixed cadence, otherwise the GIF centisecond
     * delay floored at {@see self::DEFAULT_DELAY_CS} (zero-delay frames
     * keep a real slot).
     */
    public function periodAt(int $index): float
    {
        if ($this->fixedFps !== null) {
            return 1.0 / $this->fixedFps;
        }

        return max($this->frames[$index]->delay, self::DEFAULT_DELAY_CS) / 100.0;
    }

    /**
     * Which frame owns the playback position $seconds, as an index into
     * frames(). Positions past one cycle wrap (the schedule itself loops;
     * a finite-loop host bounds the position before asking). The lookup is
     * the same strictly-increasing binary search Player's tick performs —
     * the largest k with C[k] <= the wrapped position.
     *
     * @throws \InvalidArgumentException on a negative position, or on an
     *         empty schedule, which has no frame to name.
     */
    public function frameAt(float $seconds): int
    {
        if ($this->frames === []) {
            throw new \InvalidArgumentException('sugar-animation: AnimationSchedule::frameAt() has no frame to name on an empty schedule.');
        }
        if ($seconds < 0.0) {
            throw new \InvalidArgumentException(
                'sugar-animation: AnimationSchedule::frameAt() requires a non-negative playback position, got ' . var_export($seconds, true),
            );
        }

        $total = $this->cycleSeconds();
        $within = $total > 0.0 ? fmod($seconds, $total) : 0.0;

        $lo = 0;
        $hi = count($this->frames) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2) + 1;
            if ($this->cumulative[$mid] <= $within) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }

    /**
     * sa-S19 (sugar-animation-069) test seam, now owned by the schedule:
     * total prefix-sum table builds since process start. The rebuild law
     * is per (frames, fixedFps) identity, so a caller measures the DELTA
     * across the sequence it pins. Player::scheduleTableBuildCount()
     * delegates here.
     *
     * @internal
     */
    public static function buildCount(): int
    {
        return self::$builds;
    }

    private static int $builds = 0;
}
