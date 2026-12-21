<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tabs;

/**
 * How a width-bounded {@see Tabs} bar answers a width it cannot fill with
 * its active tab ({@see Tabs::withWidthPolicy()}).
 *
 * Original SugarCraft work: upstream bubbles has no tab bar, so there is
 * no upstream counterpart to mirror.
 */
enum TabWidthPolicy
{
    /**
     * The default: when the bar cannot draw the first tab of its scroll
     * window whole, it draws the scroll marks alone — the overflow
     * indicators without a clipped tab — and {@see Tabs::spans()} reports
     * no tab. This is the frame every observed consumer pre-computed for
     * itself (sugar-widgets-009); the bar now shows it by default. A lone
     * oversized tab with nothing scrolled away is the one narrow case that
     * stays clipped: marks would promise a scroll with nowhere to go.
     */
    case MarksWhenClipped;

    /**
     * The historical frame: an overflowing first tab is drawn clipped to
     * the bar's cells and keeps its visible span.
     */
    case ClipActive;
}
