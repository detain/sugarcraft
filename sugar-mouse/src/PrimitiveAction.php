<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

/**
 * Primitive marker-geometry action vocabulary — the actions the Mark/Scan
 * hit-testing layer speaks.
 *
 * Renamed from `MouseAction` (sugar-mouse-009, 2026-12-17): the old name
 * collided with {@see \SugarCraft\Core\MouseAction} — three button/action
 * vocabularies meet in this package (core's wire enum, this primitive's,
 * sugar-input's numeric codes) and one class name serving two of them
 * made every same-name import a reader trap. The old name stays loadable
 * as a dated deprecated alias (see MouseAction.php).
 *
 * Named after bubbletea v1's MouseAction type (mouse.go:71); the
 * vocabulary is this port's own — upstream splits press/release/motion
 * from wheel (a button there), and bubbletea v2 dropped the type for
 * per-event message types. bubblezone has no mouse-action enum.
 * (Verified by clone charmbracelet/bubbletea @ v1.3.4 + v2.4.1 and
 * lrstanley/bubblezone @ master 3179700, 2026-12-17.)
 *
 * Press / Release form a click pair; Drag fires during a held button;
 * Scroll is a separate axis (not a click).
 */
enum PrimitiveAction: string
{
    /** Button pressed down — starts a potential click. */
    case Press = 'press';

    /** Button released — completes a click if it matches the last Press. */
    case Release = 'release';

    /** Button held and mouse moved — not a click; {@see ZoneClickTracker} suppresses the duplicate presses it fires. */
    case Drag = 'drag';

    /** Scroll wheel activated — not a click; the trackers ignore it. */
    case Scroll = 'scroll';

    /**
     * Button numbers as the terminal wire reports them (the X10/SGR `b`
     * field low bits), kept here so a hand-built {@see MouseEvent} can read
     * naturally.  This is the PRIMITIVE vocabulary: core owns its own
     * MouseButton enum, sugar-input a third spelling,
     * {@see \SugarCraft\Mouse\Zones\Zone::toMouseEvent()} is the bridge
     * from the core message types to this one, and
     * {@see MouseEvent::fromMouseEvent()} the inverse.
     */
    public const BUTTON_LEFT = 0;
    public const BUTTON_MIDDLE = 1;
    public const BUTTON_RIGHT = 2;

    /**
     * xterm reports wheel ticks as pseudo-buttons in the same `b` field:
     * every `1006`-style protocol decoder needs this pair, so it lives here
     * spelled, not as a magic number at each use site.
     */
    public const BUTTON_WHEEL_UP = 64;
    public const BUTTON_WHEEL_DOWN = 65;
}
