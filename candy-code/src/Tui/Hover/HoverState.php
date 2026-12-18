<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Hover;

/**
 * The pointer's hover state, and what the message being handled did to it.
 *
 * Static for the reason the chrome click tracker is: `App` is immutable, and
 * a motion that changes nothing must be able to hand back the SAME App so
 * the runtime's revision memo can skip the frame. A field would force a
 * rebuild — a new revision and a full render — for every cell the pointer
 * crosses.
 *
 * Two (or rather two-and-a-half) per-message verdicts ride here for
 * `App::update()` to read once the message is handled: the motion was INERT
 * (nothing a frame shows moved, so keep the revision), or the highlight
 * moved and nothing else did — the hover target CHANGED, or, with a menu
 * open, its lit row (the next frame may then repaint the chrome over the
 * cached one instead of rendering again). {@see beginMessage()} clears them.
 */
final class HoverState
{
    private static ?HoverTarget $target = null;

    /** @var ?array{0: int, 1: int} */
    private static ?array $pointer = null;

    private static bool $inert = false;

    private static bool $changed = false;

    private static bool $rowChanged = false;

    private function __construct()
    {
    }

    /** The highlighted clickable, or null. */
    public static function target(): ?HoverTarget
    {
        return self::$target;
    }

    /**
     * The last cell button-less motion reported (frame-absolute, 1-based),
     * or null before any. A full render re-tests it against the fresh zone
     * maps, so the highlight never sits on content that moved.
     *
     * @return ?array{0: int, 1: int}
     */
    public static function pointer(): ?array
    {
        return self::$pointer;
    }

    /** Clear the per-message verdicts; `App::update()` calls it first. */
    public static function beginMessage(): void
    {
        self::$inert = false;
        self::$changed = false;
        self::$rowChanged = false;
    }

    /** This message moved nothing a frame shows. */
    public static function markInert(): void
    {
        self::$inert = true;
    }

    public static function wasInert(): bool
    {
        return self::$inert;
    }

    /** This message moved the highlight and nothing else. */
    public static function wasHoverChange(): bool
    {
        return self::$changed;
    }

    /**
     * The lit row of an open menu moved, and nothing else did. Same verdict
     * as a hover change — the next frame needs only the chrome's row bytes,
     * painted over the cached frame — but named apart because it is the
     * cascade's highlight moving, not the hover target's.
     */
    public static function markRowChange(): void
    {
        self::$rowChanged = true;
    }

    /** The lit row of an open menu moved, and nothing else did. */
    public static function wasRowChange(): bool
    {
        return self::$rowChanged;
    }

    /**
     * Record button-less motion at ($x, $y) over $target (null: over no
     * hoverable). Motion that stays on the current target is inert; a new
     * target (or leaving one) is a hover change.
     */
    public static function point(int $x, int $y, ?HoverTarget $target): void
    {
        self::$pointer = [$x, $y];

        if ($target === null ? self::$target === null : $target->sameAs(self::$target)) {
            self::$inert = true;

            return;
        }

        self::$target = $target;
        self::$changed = true;
    }

    /**
     * Replace the target after a full render re-resolved the pointer, with
     * no verdict: the frame being painted already reads the new value.
     */
    public static function retarget(?HoverTarget $target): void
    {
        self::$target = $target;
    }

    /** Forget everything — the suite's isolation seam. */
    public static function reset(): void
    {
        self::$target = null;
        self::$pointer = null;
        self::$inert = false;
        self::$changed = false;
        self::$rowChanged = false;
    }
}
