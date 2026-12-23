<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

/**
 * Generates a per-line prefix string for list rendering.
 *
 * Dated no-direct-symbol note: the gutter vocabulary comes from
 * treilik/bubblelister (credited at README.md :593-595), but no one-to-one
 * Go interface symbol is claimed for this contract — the cite names the
 * design door, not a method (sugar-treelist-046).
 *
 * `initPrefixer()` is called once PER ITEM of a rendering pass (not once per
 * pass) to (re)initialise state and report the width reserved for prefixes;
 * `prefix()` is then called once per line of that item to produce the actual
 * prefix string. Because every item's returned width feeds its own layout,
 * implementations must derive any padding from a pass-invariant value —
 * e.g. `$totalItems`, not `$currentIndex` — or columns render ragged.
 * The reservation is charged against the content wrap budget on EVERY line
 * of the item — also on lines where `prefix()` returns something narrower
 * than the declared width (the wrap budget stays the declared one; padding
 * is measured from the actual row). A return wider than the reservation
 * cannot overrun the viewport: the Model clamps every assembled row to it
 * (sugar-treelist-006) — the suffix gives cells first, then the prefix, and
 * only a spent gutter makes the item content fall — so a hostile gutter
 * degrades its own leg instead of corrupting sibling panes of a multi-pane
 * TUI.
 *
 * `prefix()` returns are swept to plain inline text by the Model before they
 * enter the row frame (control/ANSI bytes and zone sentinels stripped, line
 * breaks dropped), so an implementation can forge neither a frame nor a row —
 * emit visible text only and apply styling through the Model's style setters.
 * `initPrefixer()` instead receives the item's RAW value: sanitize before
 * echoing or logging it anywhere.
 *
 * Sink contract (2026-12-20, sugar-treelist-040): a render-time exception
 * escaping into the frame sink has its message painted as frame prose only
 * when this library authored that message — anything escaping an
 * implementation here is replaced by the neutral localized
 * `list.render_failed` sentence (and an `\Error`/`\TypeError` propagates to
 * the caller instead) — so text a user must read belongs in a return value or
 * in prose the host renders around the call, never in an exception message.
 */
interface Prefixer
{
    /**
     * Called once per item within a rendering pass to initialise state.
     *
     * The returned reservation must cover the widest cell count any
     * prefix() emission can carry; measure it with Width::string()
     * (\SugarCraft\Core\Util\Width — the same oracle the Model uses) when
     * the gutter carries East-Asian-Ambiguous glyphs (• ★, and the stock
     * tree gutters ╭ ├ ╰ │): they are 1 or 2 cells depending on host
     * config, and a hand-typed constant desyncs from the renderer on
     * ambiguous-wide hosts. ✦ and ◉ are NOT ambiguous (EAW=Neutral, 1 cell
     * under this measure), but neutrality is no width-proof either — the
     * neutral ☰ costs 2 cells here. Measure anything you are not certain of.
     *
     * @param \Stringable $value          The current item's value (raw, unsanitized — sanitize before echoing/logging)
     * @param int         $currentIndex   Index of the current item in the list
     * @param int         $cursorIndex    The currently selected item index
     * @param int         $lineOffset     Pass-through context value for relative markers; viewport tracking lives in the Model (cursorOffset/width/height), not here - the default hooks ignore it
     * @param int         $width          Viewport width in cells
     * @param int         $height         Viewport height in lines
     * @param int         $totalItems     Number of items in the (post-filter) list
     * @return int                         Width in cells consumed by the prefix
     */
    public function initPrefixer(
        \Stringable $value,
        int $currentIndex,
        int $cursorIndex,
        int $lineOffset,
        int $width,
        int $height,
        int $totalItems,
    ): int;

    /**
     * Return the prefix string for a given line.
     *
     * The Model sweeps this return to plain inline text before it enters the
     * row frame; anything non-text (control bytes, ANSI, sentinels, breaks)
     * is removed, never rendered.
     *
     * @param int $currentLine  0-based line index within the current item
     * @param int $totalLines   Total number of lines this item spans
     */
    public function prefix(int $currentLine, int $totalLines): string;
}
