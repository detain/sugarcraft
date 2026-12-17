<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Hover;

use SugarCraft\Core\View;

/**
 * The frame cache that lets a hover change repaint without rendering.
 *
 * A full shell render costs tens of milliseconds even on an empty session,
 * and under all-motion reporting the pointer can change targets many times a
 * second. So the last fully rendered frame is kept with the revision it was
 * rendered at, and every revision a hover change hands out is linked to it
 * ({@see chain()}). When the revision asked for is one linked to it,
 * nothing but the highlight has moved since, and the highlight is
 * painted over the cached frame: a splice on the hovered lines, no layout and
 * no rescan (the cached frame's zone maps still describe the screen). Any
 * other revision renders in full and becomes the new base.
 *
 * Safe because `App::update()` gives every message that is not provably
 * inert a fresh revision that is NOT linked, so a state change can never be
 * painted from a stale base. The two counters are the observer seam the
 * suite proves "no full-frame work per motion" with.
 */
final class HoverFrame
{
    private static ?View $base = null;

    private static ?int $baseRevision = null;

    /** @var array<int, true> revisions that differ from the base only by the highlight */
    private static array $linked = [];

    private static int $fullRenders = 0;

    private static int $overlayRenders = 0;

    private function __construct()
    {
    }

    /**
     * Revision $to differs from $from only by the hover highlight. Links
     * only onto the cached base (directly or through earlier links), so a
     * chain never outlives the frame it repaints.
     */
    public static function chain(int $from, int $to): void
    {
        if ($from === self::$baseRevision || isset(self::$linked[$from])) {
            self::$linked[$to] = true;
        }
    }

    /**
     * The frame for $revision.
     *
     * @param \Closure(): View      $render  the full render
     * @param \Closure(View): View  $overlay paints the current highlight over a base
     * @param \Closure(): void      $settle  run after a full render, before the
     *                                       overlay: re-resolves the highlight
     *                                       against the fresh zone maps
     */
    public static function view(int $revision, \Closure $render, \Closure $overlay, \Closure $settle): View
    {
        // The base's own revision renders again: the runtime never asks
        // twice for one revision (its memo answers), so a second ask is a
        // caller that changed process state behind the revision's back and
        // wants it seen.
        if (self::$base !== null && isset(self::$linked[$revision])) {
            ++self::$overlayRenders;

            return $overlay(self::$base);
        }

        ++self::$fullRenders;
        $base = $render();
        self::$base = $base;
        self::$baseRevision = $revision;
        self::$linked = [];
        $settle();

        return $overlay($base);
    }

    /** How many frames rendered in full. */
    public static function fullRenders(): int
    {
        return self::$fullRenders;
    }

    /** How many frames only repainted the highlight over the cached base. */
    public static function overlayRenders(): int
    {
        return self::$overlayRenders;
    }

    /** Forget the cached frame and the counters — the suite's isolation seam. */
    public static function reset(): void
    {
        self::$base = null;
        self::$baseRevision = null;
        self::$linked = [];
        self::$fullRenders = 0;
        self::$overlayRenders = 0;
    }
}
