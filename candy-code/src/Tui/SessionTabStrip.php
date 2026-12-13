<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;
use SugarCraft\Code\Theme;
use SugarCraft\Widgets\Tabs\ScrollWindow;
use SugarCraft\Widgets\Tabs\Tabs;
use SugarCraft\Widgets\Tabs\TabSpan;

/**
 * The session tab strip: one line, the active tab highlighted, scrolled
 * sideways so the active tab is always on it.
 *
 * Drawn by sugar-widgets Tabs (CC2-TABS, the P2-2 consumer that was left),
 * configured identically to its landed siblings {@see Settings\SettingsTabStrip}
 * and {@see MediaForm\FormTabs}: a bare `│` divider, ` label ` cells,
 * `‹`/`›` scroll marks joined to the tabs, and the first window that keeps
 * the active tab. The old strip computed its own anchor-fill overflow and
 * hand-painted `[name]`/` name `/`|` chrome with a ` … +N` counted marker;
 * the widget owns that math now, and the counted marker becomes the scroll
 * marks the sibling strips already show. The strip and its hit spans both
 * come from that one bar.
 *
 * Unlike those frames, the session shell DOES carry a zone scanner and its
 * zones are keyed by the deck's stable tab ids (`tab:<id>`), not by index —
 * so the caller splices Mark::zone sentinels into the span columns AFTER
 * {@see Tabs::view()} paints. The widget sanitizes its labels
 * (Sanitize::untrustedForMarkedFrames), which is exactly why a forged zone
 * sentinel in a session name can never ride in as a label, and why real
 * zones must be applied after the view. The bar is never focused and never
 * sees a key: Ctrl+Tab cycling rides the host's key bindings into Chat
 * ({@see SessionTabs}'s raw byte tables stay SessionDeck::cycle's wire-decode
 * service), matching the sibling strips' host-side key law.
 */
final class SessionTabStrip
{
    private function __construct()
    {
    }

    /**
     * The strip and the span each painted tab occupies.
     *
     * @param list<string> $labels  plain, already-clipped names, deck order
     * @param int<0, max>  $active  index of the tab to highlight
     *
     * @return array{0: string, 1: list<array{0: int, 1: int, 2: int}>} [line, [from, to (exclusive), tab index]]
     */
    public static function render(array $labels, int $active, int $width, Theme $theme): array
    {
        if ($labels === [] || $width <= 0) {
            return ['', []];
        }

        $mark = Style::new()->foreground($theme->shellMuted);

        // Narrow-width guard (same as the settings strip): when the active tab
        // cannot fit with the marks around it, the strip has always drawn the
        // marks alone, with no tab and no hit span; Tabs would draw the active
        // tab clipped instead.
        $marks = ($active > 0 ? 1 : 0) + ($active < \count($labels) - 1 ? 1 : 0);
        if (Width::string(' ' . $labels[$active] . ' ') + $marks > $width) {
            return [($active > 0 ? $mark->render('‹') : '') . $mark->render('›'), []];
        }

        $bar = Tabs::new($labels, $width)
            ->withDivider('│')
            ->withDividerStyle(Style::new()->foreground($theme->shellSeparator))
            ->withActiveStyle(Style::new()->foreground($theme->shellPrimary)->bold()->reverse())
            ->withInactiveStyle(Style::new()->foreground($theme->shellForeground))
            ->withLabelPadding(1, 1)
            ->withScrollMarks('‹', '›', $mark, separatorAfterLeft: false, separatorBeforeRight: false)
            ->withScrollWindow(ScrollWindow::FirstKeepingActive)
            ->withActive($active);

        return [
            $bar->view(),
            array_map(static fn (TabSpan $span): array => [$span->start, $span->end, $span->index], $bar->spans()),
        ];
    }
}
