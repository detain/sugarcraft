<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Focus\FocusRing;

/**
 * The pane cycling order, expressed once as a sugar-focus ring (P4-6a).
 *
 * FocusRing is the fleet's single which-panel-has-focus primitive; the Pane
 * enum stays the public vocabulary the App and Renderer already speak. The
 * ring is built once from the enum's declaration order and memoized — no
 * per-frame construction. This mirrors the ring's own prescription: map Tab
 * to next() and Shift-Tab to previous(), and style whatever current() names.
 */
final class PaneRing
{
    private static ?FocusRing $ring = null;

    public static function ring(): FocusRing
    {
        return self::$ring ??= FocusRing::of(...array_map(
            static fn (Pane $pane): string => $pane->value,
            Pane::cases(),
        ));
    }

    public static function next(Pane $pane): Pane
    {
        return self::current(self::ring()->focus($pane->value)->next());
    }

    public static function previous(Pane $pane): Pane
    {
        return self::current(self::ring()->focus($pane->value)->previous());
    }

    private static function current(FocusRing $ring): Pane
    {
        $id = $ring->current();
        assert($id !== null, 'a non-empty ring always focuses an id');

        return Pane::from($id);
    }
}
